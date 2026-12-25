<?php

declare(strict_types=1);

namespace Conversation\Application;

use Agent\Infrastructure\ClaudeRelay;
use Agent\Infrastructure\MediaStore;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Conversation\Domain\Entities\ConversationMessageEntity;
use Conversation\Infrastructure\VideoReader;
use Conversation\Infrastructure\Whisper;
use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Shared\Domain\OwnWords;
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
 *
 * The agent works on the real files in its sandbox, at the provider: those of the creator are copied there, for as long
 * as the thread is used (providerCopy), and those it makes there come back here (keepProduced).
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

    /** What the sandbox is given. A sound or a video has tools of its own, and weighs too much. */
    private const SANDBOX_KINDS = ['image', 'pdf', 'text', 'office', 'other'];
    private const SANDBOX_MAX_BYTES = 30 * 1024 * 1024;
    /** As long as the provider keeps a sandbox nobody uses. */
    private const SANDBOX_DAYS = 30;
    /** How the agent names what it only wants to look at (LookAtFilesTool): it is not given to the creator. */
    public const CHECK = 'controle-';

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
        private ClaudeRelay $relay,
        private LoggerInterface $logger,
        private ?VideoReader $videos = null,
        private ?MediaStore $mediaStore = null,
    ) {
    }

    public function store(ConversationEntity $conversation, string $name, string $contents): ConversationAttachmentEntity
    {
        // One name, one file: they are side by side in the sandbox.
        $taken = $this->em->getConnection()->fetchFirstColumn(
            'SELECT name FROM conversation_attachment WHERE conversation_id = ?',
            [$conversation->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $dot = (int) (strrpos($name, '.') ?: strlen($name));
        for ($unique = $name, $n = 2; in_array($unique, $taken, true); $n++) {
            $unique = substr($name, 0, $dot) . " ({$n})" . substr($name, $dot);
        }

        return $this->write($conversation, $unique, $contents);
    }

    /** @return list<ConversationAttachmentEntity> The files of a thread, the oldest first. */
    public function of(ConversationEntity $conversation): array
    {
        return $this->em->getRepository(ConversationAttachmentEntity::class)->findBy(['conversation' => $conversation], ['createdAt' => 'ASC', 'id.value' => 'ASC']);
    }

    /** What the sandbox needs of something kept elsewhere: the same is not copied twice, and the page does not show it. */
    public function copy(ConversationEntity $conversation, string $name, string $contents): ConversationAttachmentEntity
    {
        $as = 'copy:' . hash('sha256', $name . "\0" . $contents);
        $copy = $this->em->getRepository(ConversationAttachmentEntity::class)->findOneBy(['conversation' => $conversation, 'producedAs' => $as]);
        if ($copy === null) {
            $copy = $this->store($conversation, $name, $contents);
            $copy->producedAs($as);
            $this->em->flush();
        }

        return $copy;
    }

    /**
     * What a browser of the agent shows of a page: the agent sees it with the result, its creator in the activity.
     *
     * @return array{files: list<array{attachment_id: string}>, preview_url: string}
     */
    public function ofPage(ConversationEntity $conversation, string $url, string $picture): array
    {
        $home = $conversation->home();
        $file = (string) $this->copy($home, 'page-' . (parse_url($url, PHP_URL_HOST) ?: 'web') . '.jpg', (string) base64_decode($picture, true))->getId();

        return [
            'files' => [['attachment_id' => $file]],
            'preview_url' => "/api/workspaces/{$home->getWorkspace()->getId()}/conversations/{$home->getId()}/files/{$file}",
        ];
    }

    /** The same file in another thread: its bytes are kept once, as long as one of them has it (erase). */
    public function share(ConversationAttachmentEntity $file, ConversationEntity $with): ConversationAttachmentEntity
    {
        $shared = new ConversationAttachmentEntity($with, $file->getFile(), $file->getName(), $file->getMediaType(), $file->getKind(), $file->getSize());
        if ($file->getText() !== null) {
            $shared->keepText($file->getText());
        }
        $this->em->persist($shared);

        return $shared;
    }

    private function write(ConversationEntity $conversation, string $name, string $contents): ConversationAttachmentEntity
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
     * @param bool $sandbox The model works in a sandbox: it gets the file itself there, on top of what it reads of it.
     * @return list<array<string,mixed>>
     */
    public function blocks(ConversationAttachmentEntity $attachment, bool $sandbox = false): array
    {
        $copy = $sandbox ? $this->providerCopy($attachment) : null;
        $read = $this->reading($attachment, $copy);

        return $copy === null ? $read : [...$read, ['type' => 'container_upload', 'file_id' => $copy]];
    }

    /**
     * The id of a file at the provider, given to it now when it does not have it any more. Null: it stays out of the
     * sandbox.
     */
    public function providerCopy(ConversationAttachmentEntity $attachment): ?string
    {
        if (!self::fitsSandbox($attachment)) {
            return null;
        }
        if ($attachment->getProviderFileId() === null) {
            try {
                $id = $this->relay->uploadFile(self::sandboxName($attachment), $attachment->getMediaType(), $this->contents($attachment), self::SANDBOX_DAYS * 86400);
            } catch (Throwable $e) {
                $this->logger->warning('A file did not reach the sandbox', ['attachment' => (string) $attachment->getId(), 'exception' => $e]);

                return null;
            }
            $attachment->copiedAs($id, new DateTimeImmutable('+' . self::SANDBOX_DAYS . ' days'));
            $this->em->flush();
        }

        return $attachment->getProviderFileId();
    }

    public static function fitsSandbox(ConversationAttachmentEntity $attachment): bool
    {
        return in_array($attachment->getKind(), self::SANDBOX_KINDS, true) && $attachment->getSize() <= self::SANDBOX_MAX_BYTES;
    }

    /** Its name in the sandbox, where the files made under one name in several answers are side by side. */
    public static function sandboxName(ConversationAttachmentEntity $attachment): string
    {
        $name = ClaudeRelay::fileName($attachment->getName());
        if ($attachment->getProducedAs() === null || $attachment->isInternal()) {
            return $name;
        }
        $dot = strrpos($name, '.') ?: strlen($name);

        return substr($name, 0, $dot) . '-' . substr((string) $attachment->getId(), -4) . substr($name, $dot);
    }

    /**
     * The files an answer made in its sandbox, brought back here: ours from now on, the provider keeps none of them. One
     * that cannot be brought back stays there, and is read from there (ConversationGeneratedFileRequestHandler).
     *
     * @param list<array{file_id:string}> $files As the answer names them.
     */
    public function keepProduced(ConversationMessageEntity $answer, array $files): void
    {
        $thread = $answer->getConversation();
        foreach ($files as ['file_id' => $id]) {
            try {
                $said = $this->relay->fileMetadata($id);
                if ((int) ($said['size_bytes'] ?? 0) > self::MAX_BYTES) {
                    continue;
                }
                $given = $this->relay->downloadFile($id);
                if ($given->getStatusCode() !== 200) {
                    throw new RuntimeException('The provider answered ' . $given->getStatusCode() . ' to a download.');
                }
                $name = basename(str_replace('\\', '/', is_string($said['filename'] ?? null) ? $said['filename'] : '')) ?: 'fichier';
                $file = $this->write($thread->home(), $name, (string) $given->getBody());
                $file->producedAs((str_starts_with($name, self::CHECK) ? 'check:' : '') . $id);
                // What a helper makes is shown where it was asked to help.
                $file->attachTo($thread->getDelegatedBy()?->getMessage() ?? $answer);
                $this->em->flush();
                $this->relay->deleteFile($id);
            } catch (Throwable $e) {
                $this->logger->warning('A file made by the agent stays at the provider', ['file' => $id, 'exception' => $e]);
            }
        }
    }

    /** The provider lost the files of this thread: each one is given to it again when it is next needed. */
    public function forgetCopies(ConversationEntity $conversation): void
    {
        foreach ($this->of($conversation) as $attachment) {
            $attachment->forgetCopy();
        }
        $this->em->flush();
    }

    /**
     * The thread is deleted: its files go too, here and at the provider. The big videos stay in the media store, where a
     * tutorial may be made of them, until the company goes (PurgeWorkspaceStorage).
     *
     * @param list<ConversationAttachmentEntity> $attachments Read before the thread was deleted.
     */
    public function erase(array $attachments): void
    {
        foreach ($attachments as $attachment) {
            $copy = $attachment->getProviderFileId();
            $file = $attachment->getFile();
            try {
                if ($copy !== null) {
                    $this->relay->deleteFile($copy);
                }
                $id = $file->getId()->getValue()->getBytes();
                $db = $this->em->getConnection();
                if (!$this->isInMediaStore($attachment) && $db->fetchOne('SELECT 1 FROM conversation_attachment WHERE file_id = ? LIMIT 1', [$id], [ParameterType::BINARY]) === false) {
                    $this->storage->delete($file->getObjectKey()->value);
                    $db->executeStatement('DELETE FROM file WHERE id = ?', [$id], [ParameterType::BINARY]);
                }
            } catch (Throwable $e) {
                $this->logger->warning('A file of a deleted thread was left behind', ['file' => $file->getObjectKey()->value, 'exception' => $e]);
            }
        }
    }

    /**
     * What the model reads of a file.
     *
     * @param ?string $copy Its id at the provider, which then reads it there instead of being sent it again each time.
     * @return list<array<string,mixed>>
     */
    private function reading(ConversationAttachmentEntity $attachment, ?string $copy): array
    {
        $name = ConversationTurns::unmarked($attachment->getName());
        $inside = static fn(string $text): string => "<contenu_du_fichier>\n" . ConversationTurns::unmarked(mb_substr($text, 0, self::TEXT_MAX_CHARS)) . "\n</contenu_du_fichier>";
        $label = sprintf(
            'Fichier joint par le créateur : « %s » (%s, %s, attachment_id=%s).%s',
            $name,
            $attachment->getMediaType(),
            self::formatBytes($attachment->getSize()),
            (string) $attachment->getId(),
            $copy === null ? '' : ' Le fichier lui-même est dans ton bac à sable : $INPUT_DIR/' . self::sandboxName($attachment),
        );
        $source = fn(string $type): array => $copy !== null
            ? ['type' => 'file', 'file_id' => $copy]
            : ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode($this->read($attachment))];
        try {
            switch ($attachment->getKind()) {
                case 'image':
                    if ($attachment->getSize() > self::IMAGE_MAX_BYTES) {
                        return [$this->text($label . ' Image trop lourde pour être lue (5 Mo au plus).')];
                    }
                    return [$this->text($label), ['type' => 'image', 'source' => $source($attachment->getMediaType())]];
                case 'pdf':
                    if ($attachment->getSize() > self::PDF_MAX_BYTES) {
                        return [$this->text($label . ' PDF trop lourd pour être lu (20 Mo au plus).')];
                    }
                    return [$this->text($label), ['type' => 'document', 'source' => $source('application/pdf')]];
                case 'video':
                    if ($attachment->getText() !== null && trim($attachment->getText()) !== '') {
                        return [$this->text($label . "\nDossier de visionnage vidéo (déjà analysé, image et son) :\n" . $inside($attachment->getText()))];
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
                            $name,
                            (string) $attachment->getId(),
                            $inside($dossier),
                        )
                    )];
                case 'text':
                case 'office':
                case 'audio':
                    $text = $this->textOf($attachment);
                    $what = $attachment->getKind() === 'audio' ? 'Transcription' : 'Contenu';
                    return [$this->text($label . "\n{$what} :\n" . $inside($text))];
                default:
                    return [$this->text($label . ($copy === null ? ' Ce format ne peut pas être lu : dis-le au créateur si tu en as besoin.' : ''))];
            }
        } catch (Throwable $e) {
            return [$this->text($label . ' Le fichier n\'a pas pu être lu' . (OwnWords::are($e) ? ' : ' . $e->getMessage() : '.'))];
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
                return "(La vidéo n'a pas pu être regardée" . (OwnWords::are($e) ? ' : ' . $e->getMessage() : '.') . " Seule sa transcription suit.)\n" . $this->transcript($attachment);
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
