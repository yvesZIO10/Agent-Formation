<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Infrastructure\MediaStore;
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
use RuntimeException;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Throwable;
use ZipArchive;

/**
 * The files of a thread: any format is kept, in private storage or S3 MediaStore (for large
 * multipart videos up to 2 GB), and exposed to the chat agent.
 *
 * Videos dropped in a thread are NEVER watched synchronously during the HTTP chat turn:
 * instead, the agent receives lightweight metadata (`attachment_id`, size, format) and proposes
 * to the creator what to do with it (`training`, `reference`, `analyze`) via `ask_questions`
 * before launching asynchronous `watch_video`. Once watched, the stored dossier is injected automatically.
 */
class ConversationAttachments
{
    public const MAX_BYTES = 95 * 1024 * 1024;
    public const MULTIPART_PART_BYTES = 8 * 1024 * 1024;
    public const MULTIPART_MAX_BYTES = 2 * 1024 * 1024 * 1024;
    public const MEDIA_S3_STORAGE = 'media_s3';
    public const VIDEO_LINK_MIME = 'application/vnd.demobox.video-link+json';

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
        private ?MediaStore $mediaStore = null,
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

    /** Registers a large file already assembled in S3/MinIO MediaStore (multipart chat upload up to 2 GB). */
    public function storeFromMediaStore(
        ConversationEntity $conversation,
        string $objectKey,
        string $name,
        string $mediaType,
        int $size,
    ): ConversationAttachmentEntity {
        $workspace = $conversation->getWorkspace();
        $file = new FileEntity($workspace, new Storage(self::MEDIA_S3_STORAGE), new ObjectKey($objectKey), new Url(null), new Size($size));
        $this->em->persist($file);
        $attachment = new ConversationAttachmentEntity($conversation, $file, $name, $mediaType, self::kindOf($name, $mediaType), $size);
        $this->em->persist($attachment);
        $this->em->flush();

        return $attachment;
    }

    /**
     * Streams a local file (e.g. downloaded from a direct/cloud/YouTube URL) into MediaStore S3
     * (O(1) RAM) when available, or PrivateStorage when smaller than MAX_BYTES.
     */
    public function storeFromLocalFile(
        ConversationEntity $conversation,
        string $localPath,
        string $name,
        string $mediaType,
    ): ConversationAttachmentEntity {
        $size = (int) @filesize($localPath);
        if ($size <= 0) {
            throw new RuntimeException('Le fichier vidéo est vide.');
        }

        $workspace = $conversation->getWorkspace();
        if ($this->mediaStore !== null && $this->mediaStore->isConfigured()) {
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $suffix = preg_match('/^[a-z0-9]{1,8}$/', $ext) === 1 ? '.' . $ext : '.mp4';
            $objectKey = sprintf('conversations/%s/%s%s', $workspace->getId(), bin2hex(random_bytes(16)), $suffix);
            $this->mediaStore->putFile($objectKey, $localPath, $mediaType);

            return $this->storeFromMediaStore($conversation, $objectKey, $name, $mediaType, $size);
        }

        if ($size > self::MAX_BYTES) {
            throw new RuntimeException('Cette vidéo dépasse 95 Mo et le stockage objet n’est pas configuré.');
        }

        $contents = (string) @file_get_contents($localPath);
        if ($contents === '') {
            throw new RuntimeException('Impossible de lire le fichier vidéo importé.');
        }

        $key = sprintf('conversations/%s/%s', $workspace->getId(), bin2hex(random_bytes(16)));
        $this->storage->write($key, $contents);

        $file = new FileEntity($workspace, new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($key), new Url(null), new Size(strlen($contents)));
        $this->em->persist($file);
        $attachment = new ConversationAttachmentEntity($conversation, $file, $name, $mediaType, self::kindOf($name, $mediaType), strlen($contents));
        $this->em->persist($attachment);
        $this->em->flush();

        return $attachment;
    }

    /**
     * Stores an external chaptered video link (`embed_chapters` mode, zero video download) with its
     * structured JSON metadata and pre-cached Markdown dossier for the chat agent.
     *
     * @param array<string,mixed> $metadata
     */
    public function storeVideoLink(
        ConversationEntity $conversation,
        string $title,
        array $metadata,
        string $dossierMarkdown,
    ): ConversationAttachmentEntity {
        $json = json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $workspace = $conversation->getWorkspace();
        $key = sprintf('conversations/%s/%s.json', $workspace->getId(), bin2hex(random_bytes(16)));
        $this->storage->write($key, $json);

        $file = new FileEntity($workspace, new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($key), new Url(null), new Size(strlen($json)));
        $this->em->persist($file);

        $cleanName = mb_substr(trim($title) !== '' ? trim($title) : 'Vidéo externe', 0, 220);
        $attachment = new ConversationAttachmentEntity($conversation, $file, $cleanName, self::VIDEO_LINK_MIME, 'video_link', strlen($json));
        $attachment->keepText(mb_convert_encoding($dossierMarkdown, 'UTF-8', 'UTF-8'));
        $this->em->persist($attachment);
        $this->em->flush();

        return $attachment;
    }

    public static function kindOf(string $name, string $mediaType): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            $mediaType === self::VIDEO_LINK_MIME => 'video_link',
            in_array($mediaType, self::IMAGE_TYPES, true) => 'image',
            $mediaType === 'application/pdf' => 'pdf',
            isset(self::OFFICE_PARTS[$extension]) => 'office',
            str_starts_with($mediaType, 'audio/') => 'audio',
            str_starts_with($mediaType, 'video/') || in_array($extension, ['mp4', 'mov', 'webm', 'mkv', 'm4v'], true) => 'video',
            str_starts_with($mediaType, 'text/') || in_array($mediaType, ['application/json', 'application/xml'], true) => 'text',
            default => 'other',
        };
    }

    public function isInMediaStore(ConversationAttachmentEntity $attachment): bool
    {
        return $attachment->getFile()->getStorage()->value === self::MEDIA_S3_STORAGE;
    }

    public function cursorSidecarKey(ConversationAttachmentEntity $attachment): string
    {
        return $attachment->getFile()->getObjectKey()->value . '.cursor.json';
    }

    /**
     * Stores an OpenScreen v2 `.cursor.json` sidecar right next to a video attachment without
     * attaching it as a chat text block (zero LLM prompt bloat).
     */
    public function storeCursorSidecar(ConversationAttachmentEntity $attachment, string $cursorJson): bool
    {
        if (trim($cursorJson) === '') {
            return false;
        }
        $key = $this->cursorSidecarKey($attachment);
        if ($this->isInMediaStore($attachment)) {
            if ($this->mediaStore === null || !$this->mediaStore->isConfigured()) {
                return false;
            }
            $this->mediaStore->put($key, $cursorJson, 'application/json');

            return true;
        }

        $this->storage->write($key, $cursorJson);

        return true;
    }

    /**
     * Reads the optional OpenScreen v2 `.cursor.json` sidecar stored beside a video attachment.
     */
    public function readCursorSidecar(ConversationAttachmentEntity $attachment): ?string
    {
        $key = $this->cursorSidecarKey($attachment);
        try {
            if ($this->isInMediaStore($attachment)) {
                if ($this->mediaStore === null || !$this->mediaStore->isConfigured()) {
                    return null;
                }
                $size = $this->mediaStore->size($key);
                if ($size === null || $size <= 0 || $size > 4 * 1024 * 1024) {
                    return null;
                }
                $streamed = $this->mediaStore->stream($key);
                if ($streamed === null) {
                    return null;
                }
                $raw = (string) $streamed['body']->getContents();

                return $raw !== '' ? $raw : null;
            }

            if (!$this->storage->fileExists($key)) {
                return null;
            }
            $raw = $this->storage->read($key);

            return $raw !== '' ? $raw : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * The content blocks the chat agent gets for a file.
     *
     * @return list<array<string,mixed>>
     */
    public function blocks(ConversationAttachmentEntity $attachment): array
    {
        $label = sprintf(
            'Fichier joint par le créateur : « %s » (%s, %s, attachment_id=%s).',
            $attachment->getName(),
            $attachment->getMediaType(),
            self::formatBytes($attachment->getSize()),
            (string) $attachment->getId(),
        );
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
                case 'video':
                    if ($attachment->getText() !== null && trim($attachment->getText()) !== '') {
                        return [$this->text($label . "\nDossier de visionnage vidéo (déjà analysé, image et son) :\n" . mb_substr($attachment->getText(), 0, self::TEXT_MAX_CHARS))];
                    }

                    return [$this->text(
                        $label . "\n"
                        . "Cette vidéo n'a PAS encore été visionnée par le moteur vidéo. Ne suppose jamais son contenu.\n"
                        . "Si l'intention du créateur n'est pas déjà explicitement précisée dans son message, propose-lui clairement via `ask_questions` ce qu'il souhaite en faire :\n"
                        . "1. Transformer en module de formation (découpage en étapes, gestes fins, sons clés, vigilance, captures annotées, voix off, quiz → `watch_video` avec `mode=\"training\"`)\n"
                        . "2. Utiliser comme référence de style pour créer un film (`watch_video` avec `mode=\"reference\"` ou `import_media_to_project` avec `as_reference=true`)\n"
                        . "3. Juste analyser la vidéo (`watch_video` avec `mode=\"analyze\"`).\n"
                        . "Si le créateur a déjà clairement exprimé son choix, lance directement `watch_video` avec `attachment_id=\"" . $attachment->getId() . "\"` et le `mode` correspondant."
                    )];
                case 'video_link':
                    $dossier = trim((string) ($attachment->getText() ?? ''));
                    if ($dossier === '') {
                        $dossier = $this->read($attachment);
                    }

                    return [$this->text(
                        sprintf(
                            "Lien vidéo embarqué joint par le créateur : « %s » (attachment_id=%s, mode lecteur chapitré sans téléchargement).\n\n%s",
                            $attachment->getName(),
                            (string) $attachment->getId(),
                            mb_substr($dossier, 0, self::TEXT_MAX_CHARS),
                        )
                    )];
                case 'text':
                case 'office':
                case 'audio':
                    $text = $this->textOf($attachment);
                    $what = $attachment->getKind() === 'audio' ? 'Transcription' : 'Contenu';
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

    /** Streams a stored attachment (PrivateStorage or S3 MediaStore) to a local temp file (caller must unlink). */
    public function localCopy(ConversationAttachmentEntity $attachment): string
    {
        $ext = strtolower(pathinfo($attachment->getName(), PATHINFO_EXTENSION));
        $suffix = preg_match('/^[a-z0-9]{1,8}$/', $ext) === 1 ? '.' . $ext : '';
        $base = (string) tempnam(sys_get_temp_dir(), 'attachment_');
        $path = $suffix !== '' ? $base . $suffix : $base;
        if ($suffix !== '') {
            @unlink($base);
        }

        if ($this->isInMediaStore($attachment)) {
            if ($this->mediaStore === null || !$this->mediaStore->isConfigured()) {
                throw new RuntimeException('Stockage média indisponible.');
            }
            $streamed = $this->mediaStore->stream($attachment->getFile()->getObjectKey()->value);
            if ($streamed === null) {
                throw new RuntimeException('Fichier vidéo introuvable dans le stockage.');
            }
            $out = fopen($path, 'wb');
            if ($out === false) {
                throw new RuntimeException('Impossible de créer le fichier temporaire.');
            }
            try {
                $body = $streamed['body'];
                while (!$body->eof()) {
                    $chunk = $body->read(1024 * 1024);
                    if ($chunk !== '') {
                        fwrite($out, $chunk);
                    }
                }
            } finally {
                fclose($out);
            }

            return $path;
        }

        file_put_contents($path, $this->read($attachment));

        return $path;
    }

    /** Streams a media_s3 attachment directly for HTTP responses (supports optional Range header). */
    public function streamFromMediaStore(ConversationAttachmentEntity $attachment, ?string $range = null): ?array
    {
        if (!$this->isInMediaStore($attachment) || $this->mediaStore === null || !$this->mediaStore->isConfigured()) {
            return null;
        }

        return $this->mediaStore->stream($attachment->getFile()->getObjectKey()->value, $range);
    }

    /** Transcribes a local video/audio file with Whisper (used as fallback for drivers without native audio). */
    public function transcribeLocalFile(string $localPath): string
    {
        return $this->whisper->transcribe($localPath);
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

    /** The bytes of a file joined to a thread (for non-streaming small files). */
    public function contents(ConversationAttachmentEntity $attachment): string
    {
        if ($this->isInMediaStore($attachment)) {
            $streamed = $this->streamFromMediaStore($attachment);
            if ($streamed === null) {
                throw new RuntimeException('Fichier introuvable dans le stockage.');
            }

            return (string) $streamed['body']->getContents();
        }

        return $this->read($attachment);
    }

    private function read(ConversationAttachmentEntity $attachment): string
    {
        return $this->storage->read($attachment->getFile()->getObjectKey()->value);
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024 * 1024) {
            return number_format($bytes / (1024 * 1024 * 1024), 2, ',', ' ') . ' Go';
        }
        if ($bytes >= 1024 * 1024) {
            return number_format($bytes / (1024 * 1024), 1, ',', ' ') . ' Mo';
        }

        return number_format(max(1, $bytes / 1024), 0, ',', ' ') . ' Ko';
    }

    /** @return array{type:string,text:string} */
    private function text(string $text): array
    {
        return ['type' => 'text', 'text' => $text];
    }
}
