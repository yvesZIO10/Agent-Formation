<?php

declare(strict_types=1);

namespace Conversation\Application;

use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Infrastructure\VideoReader;
use Conversation\Infrastructure\Whisper;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Throwable;
use ZipArchive;

/**
 * The files of a thread: any format is kept, in private storage, and turned
 * into what Claude can read. Images and PDF go as they are; text, and the
 * text of Office documents, as text; audio as its transcript (Whisper, on our
 * server); video as the reference sheet the video reading model writes of it,
 * image and sound, or its transcript when no such model is set. The rest is named, and Claude says it cannot open it.
 *
 * A file is never served back as a page: it stays a download.
 */
class ConversationAttachments
{
    public const MAX_BYTES = 95 * 1024 * 1024;

    /** What Claude takes as an image or a document, under the limits of the API. */
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    private const PDF_MAX_BYTES = 20 * 1024 * 1024;
    private const TEXT_MAX_CHARS = 150_000;

    private const OFFICE_PARTS = [
        'docx' => '#^word/(document|header\d*|footer\d*)\.xml$#',
        'xlsx' => '#^xl/(sharedStrings|worksheets/sheet\d+)\.xml$#',
        'pptx' => '#^ppt/slides/slide\d+\.xml$#',
        'odt' => '#^content\.xml$#',
        'ods' => '#^content\.xml$#',
        'odp' => '#^content\.xml$#',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private PrivateStorageInterface $storage,
        private Whisper $whisper,
        private ?VideoReader $videos = null,
    ) {
    }

    public function store(ConversationEntity $conversation, string $name, string $contents): ConversationAttachmentEntity
    {
        $mediaType = strtolower((string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents)) ?: 'application/octet-stream';
        $workspace = $conversation->getWorkspace();
        $key = sprintf('conversations/%s/%s', $workspace->getId(), bin2hex(random_bytes(16)));
        $this->storage->write($key, $contents);

        $file = new FileEntity($workspace, new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($key), new Url(null), new Size(strlen($contents)));
        $this->em->persist($file);
        $attachment = new ConversationAttachmentEntity($conversation, $file, $name, $mediaType, self::kindOf($name, $mediaType), strlen($contents));
        $this->em->persist($attachment);

        return $attachment;
    }

    public static function kindOf(string $name, string $mediaType): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            in_array($mediaType, self::IMAGE_TYPES, true) => 'image',
            $mediaType === 'application/pdf' => 'pdf',
            isset(self::OFFICE_PARTS[$extension]) => 'office',
            str_starts_with($mediaType, 'audio/') => 'audio',
            str_starts_with($mediaType, 'video/') => 'video',
            str_starts_with($mediaType, 'text/') || in_array($mediaType, ['application/json', 'application/xml'], true) => 'text',
            default => 'other',
        };
    }

    /**
     * The content blocks Claude gets for a file, read once and kept.
     *
     * @return list<array<string,mixed>>
     */
    public function blocks(ConversationAttachmentEntity $attachment): array
    {
        $label = sprintf('Fichier joint par le créateur : « %s » (%s).', $attachment->getName(), $attachment->getMediaType());
        try {
            switch ($attachment->getKind()) {
                case 'image':
                    if ($attachment->getSize() > self::IMAGE_MAX_BYTES) {
                        return [$this->text($label . ' Image trop lourde pour être lue (5 Mo au plus).')];
                    }
                    return [$this->text($label), ['type' => 'image', 'source' => [
                        'type' => 'base64', 'media_type' => $attachment->getMediaType(), 'data' => base64_encode($this->read($attachment)),
                    ]]];
                case 'pdf':
                    if ($attachment->getSize() > self::PDF_MAX_BYTES) {
                        return [$this->text($label . ' PDF trop lourd pour être lu (20 Mo au plus).')];
                    }
                    return [$this->text($label), ['type' => 'document', 'source' => [
                        'type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($this->read($attachment)),
                    ]]];
                case 'text':
                case 'office':
                case 'audio':
                case 'video':
                    $text = $this->textOf($attachment);
                    $what = match (true) {
                        $attachment->getKind() === 'video' && $this->videos?->isConfigured() === true => 'Ce que montre la vidéo, image et son',
                        in_array($attachment->getKind(), ['audio', 'video'], true) => 'Transcription',
                        default => 'Contenu',
                    };
                    return [$this->text($label . "\n{$what} :\n" . mb_substr($text, 0, self::TEXT_MAX_CHARS))];
                default:
                    return [$this->text($label . ' Ce format ne peut pas être lu : dis-le au créateur si tu en as besoin.')];
            }
        } catch (Throwable $e) {
            return [$this->text($label . ' Le fichier n\'a pas pu être lu : ' . $e->getMessage())];
        }
    }

    /** The text of a file, kept after the first reading: a transcript or a video's sheet is not made twice. */
    public function textOf(ConversationAttachmentEntity $attachment): string
    {
        if ($attachment->getText() !== null) {
            return $attachment->getText();
        }
        if ($attachment->getKind() === 'video' && $this->videos?->isConfigured() === true) {
            try {
                $text = $this->videoSheet($attachment);
            } catch (Throwable $e) {
                // Not kept: the next turn watches it again.
                return "(La vidéo n'a pas pu être regardée : {$e->getMessage()} Seule sa transcription suit.)\n" . $this->transcript($attachment);
            }
        } else {
            $text = match ($attachment->getKind()) {
                'office' => $this->officeText($attachment),
                'audio', 'video' => $this->transcript($attachment),
                default => $this->read($attachment),
            };
        }
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $attachment->keepText($text);
        $this->em->flush();

        return $text;
    }

    /** An Office document is a zip of XML: its text is the text of its parts. */
    private function officeText(ConversationAttachmentEntity $attachment): string
    {
        $extension = strtolower(pathinfo($attachment->getName(), PATHINFO_EXTENSION));
        $path = $this->localCopy($attachment);
        try {
            $zip = new ZipArchive();
            if ($zip->open($path) !== true) {
                return '';
            }
            $parts = [];
            for ($i = 0; $i < $zip->numFiles && $i < 2000; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match(self::OFFICE_PARTS[$extension], $name) === 1) {
                    $xml = (string) $zip->getFromIndex($i, 5 * 1024 * 1024);
                    $xml = preg_replace('#</(w:p|a:p|text:p|row)>#', "\n", $xml);
                    $parts[] = trim(html_entity_decode(strip_tags((string) $xml), ENT_QUOTES | ENT_XML1, 'UTF-8'));
                }
            }
            $zip->close();

            return trim(implode("\n\n", array_filter($parts)));
        } finally {
            @unlink($path);
        }
    }

    /** What the video reading model saw and heard, written on what Whisper heard when it can. */
    private function videoSheet(ConversationAttachmentEntity $attachment): string
    {
        $path = $this->localCopy($attachment);
        try {
            try {
                $heard = $this->whisper->transcribe($path);
            } catch (Throwable) {
                $heard = '';
            }

            return (string) $this->videos?->read($path, $heard);
        } finally {
            @unlink($path);
        }
    }

    private function transcript(ConversationAttachmentEntity $attachment): string
    {
        $path = $this->localCopy($attachment);
        try {
            return $this->whisper->transcribe($path);
        } finally {
            @unlink($path);
        }
    }

    /** The bytes of a file joined to a thread. */
    public function contents(ConversationAttachmentEntity $attachment): string
    {
        return $this->read($attachment);
    }

    private function read(ConversationAttachmentEntity $attachment): string
    {
        return $this->storage->read($attachment->getFile()->getObjectKey()->value);
    }

    private function localCopy(ConversationAttachmentEntity $attachment): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'attachment');
        file_put_contents($path, $this->read($attachment));

        return $path;
    }

    /** @return array{type:string,text:string} */
    private function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }
}
