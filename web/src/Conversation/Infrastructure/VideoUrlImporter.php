<?php

declare(strict_types=1);

namespace Conversation\Infrastructure;

use Ai\Infrastructure\VideoVision\FfmpegVideoInspector;
use Conversation\Application\ConversationAttachments;
use Conversation\Domain\Entities\ConversationAttachmentEntity;
use Conversation\Domain\Entities\ConversationEntity;
use Easy\Container\Attributes\Inject;
use Learning\Application\Courses;
use Psr\Http\Message\RequestFactoryInterface;
use RuntimeException;
use Shared\Infrastructure\Http\Exceptions\ResponseTooLargeException;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;

/**
 * Unified video-by-URL importer supporting all 3 product use cases:
 *
 * 1. Direct video files & enterprise cloud links (MP4/MOV/WebM/MKV, Google Drive,
 *    SharePoint/OneDrive, Dropbox, Loom, S3/CDN): SSRF-guarded streaming download
 *    into a real `video` attachment ready for Video Vision (Astra) + Studio montage.
 * 2. YouTube / Vimeo full import (`strategy = 'download' | 'auto'`, best-effort via `yt-dlp`):
 *    downloads up to 1080p MP4 into a real `video` attachment for full Vision + Studio montage.
 *    If YouTube restricts server-side downloads (bot check, sign-in gate, geo/age) or `yt-dlp`
 *    is unavailable, NEVER attempts any bypass — transparently falls back to Use Case 3.
 * 3. YouTube / Vimeo / Loom chaptered embed (`strategy = 'embed_chapters'`, zero download):
 *    fetches official oEmbed metadata + public chapters + public captions when exposed,
 *    storing a rich `video_link` dossier so the agent builds a chaptered embed lesson + summary + quiz.
 */
class VideoUrlImporter
{
    public const STRATEGY_AUTO = 'auto';
    public const STRATEGY_DOWNLOAD = 'download';
    public const STRATEGY_EMBED = 'embed_chapters';
    public const STRATEGIES = [self::STRATEGY_AUTO, self::STRATEGY_DOWNLOAD, self::STRATEGY_EMBED];

    public const SOURCE_YOUTUBE = 'youtube';
    public const SOURCE_VIMEO = 'vimeo';
    public const SOURCE_LOOM = 'loom';
    public const SOURCE_GDRIVE = 'gdrive';
    public const SOURCE_CLOUD = 'cloud';
    public const SOURCE_DIRECT = 'direct';

    public const MAX_DOWNLOAD_BYTES = 500 * 1024 * 1024;
    private const MAX_META_BYTES = 4 * 1024 * 1024;
    private const DOWNLOAD_TIMEOUT_SECONDS = 300.0;
    private const META_TIMEOUT_SECONDS = 20.0;
    private const YT_DLP_TIMEOUT_SECONDS = 240;

    private const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm', 'mkv', 'm4v', 'avi', 'mpeg', 'mpg'];

    private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    public function __construct(
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private FfmpegVideoInspector $inspector,
        private ConversationAttachments $attachments,
        #[Inject('option.video_url.yt_dlp')]
        private ?string $ytDlpBinary = null,
    ) {
    }

    /**
     * Classifies an HTTPS URL and extracts canonical platform identifiers without network I/O.
     *
     * @return array{
     *   url: string,
     *   source: string,
     *   platform_id: ?string,
     *   canonical_url: string,
     *   embed: array{kind: string, url: ?string},
     *   supports_embed: bool,
     *   default_strategy: string
     * }
     */
    public static function classify(string $rawUrl): array
    {
        $url = trim($rawUrl);
        if ($url === '' || mb_strlen($url) > 2000) {
            throw new RuntimeException('Veuillez saisir une adresse HTTPS valide.');
        }
        $parts = parse_url($url);
        if (
            !is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            throw new RuntimeException('Seules les adresses HTTPS publiques sont acceptées.');
        }

        $host = strtolower((string) preg_replace('/^(www|m)\./', '', (string) $parts['host']));
        $path = (string) ($parts['path'] ?? '');
        parse_str((string) ($parts['query'] ?? ''), $query);

        // 1. YouTube
        $youtubeId = match (true) {
            $host === 'youtu.be' => explode('/', ltrim($path, '/'))[0] ?? '',
            in_array($host, ['youtube.com', 'music.youtube.com', 'youtube-nocookie.com'], true)
                && $path === '/watch' => is_string($query['v'] ?? null) ? $query['v'] : '',
            in_array($host, ['youtube.com', 'music.youtube.com', 'youtube-nocookie.com'], true)
                && preg_match('#^/(embed|shorts|live|v)/([^/?&]+)#', $path, $m) === 1 => $m[2],
            default => '',
        };
        if (preg_match('/^[A-Za-z0-9_-]{6,20}$/', $youtubeId) === 1) {
            $canonical = "https://www.youtube.com/watch?v={$youtubeId}";

            return [
                'url' => $url,
                'source' => self::SOURCE_YOUTUBE,
                'platform_id' => $youtubeId,
                'canonical_url' => $canonical,
                'embed' => Courses::embed($canonical),
                'supports_embed' => true,
                'default_strategy' => self::STRATEGY_AUTO,
            ];
        }

        // 2. Vimeo
        if (in_array($host, ['vimeo.com', 'player.vimeo.com'], true) && preg_match('#/(\d{5,12})(/|$)#', $path, $m) === 1) {
            $vimeoId = $m[1];
            $canonical = "https://vimeo.com/{$vimeoId}";

            return [
                'url' => $url,
                'source' => self::SOURCE_VIMEO,
                'platform_id' => $vimeoId,
                'canonical_url' => $canonical,
                'embed' => Courses::embed($canonical),
                'supports_embed' => true,
                'default_strategy' => self::STRATEGY_AUTO,
            ];
        }

        // 3. Loom
        if ($host === 'loom.com' && preg_match('#^/(share|embed)/([A-Za-z0-9]{16,48})#', $path, $m) === 1) {
            $loomId = $m[2];
            $canonical = "https://www.loom.com/share/{$loomId}";

            return [
                'url' => $url,
                'source' => self::SOURCE_LOOM,
                'platform_id' => $loomId,
                'canonical_url' => $canonical,
                'embed' => Courses::embed($canonical),
                'supports_embed' => true,
                'default_strategy' => self::STRATEGY_DOWNLOAD,
            ];
        }

        // 4. Google Drive
        if ($host === 'drive.google.com' || $host === 'drive.usercontent.google.com') {
            $driveId = '';
            if (preg_match('#/file/d/([A-Za-z0-9_-]{10,120})#', $path, $m) === 1) {
                $driveId = $m[1];
            } elseif (is_string($query['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{10,120}$/', $query['id']) === 1) {
                $driveId = $query['id'];
            }
            if ($driveId !== '') {
                return [
                    'url' => $url,
                    'source' => self::SOURCE_GDRIVE,
                    'platform_id' => $driveId,
                    'canonical_url' => "https://drive.google.com/uc?export=download&id={$driveId}",
                    'embed' => ['kind' => 'page', 'url' => null],
                    'supports_embed' => false,
                    'default_strategy' => self::STRATEGY_DOWNLOAD,
                ];
            }
        }

        // 5. SharePoint / OneDrive / Dropbox
        if (
            str_ends_with($host, '.sharepoint.com')
            || $host === '1drv.ms'
            || $host === 'onedrive.live.com'
            || $host === 'dropbox.com'
            || str_ends_with($host, '.dropbox.com')
            || $host === 'dl.dropboxusercontent.com'
        ) {
            return [
                'url' => $url,
                'source' => self::SOURCE_CLOUD,
                'platform_id' => null,
                'canonical_url' => self::normalizeCloudDownloadUrl($url, $host),
                'embed' => ['kind' => 'page', 'url' => null],
                'supports_embed' => false,
                'default_strategy' => self::STRATEGY_DOWNLOAD,
            ];
        }

        // 6. Direct video file / S3 / CDN URL
        return [
            'url' => $url,
            'source' => self::SOURCE_DIRECT,
            'platform_id' => null,
            'canonical_url' => $url,
            'embed' => ['kind' => 'page', 'url' => null],
            'supports_embed' => false,
            'default_strategy' => self::STRATEGY_DOWNLOAD,
        ];
    }

    /**
     * Imports a video URL into a creator chat conversation according to the chosen strategy.
     *
     * @return array{
     *   attachment: ConversationAttachmentEntity,
     *   mode: 'video_file'|'embed_chapters',
     *   source: string,
     *   fallback_used: bool,
     *   fallback_reason: ?string,
     *   title: string,
     *   embed: array{kind: string, url: ?string},
     *   chapters: list<array{start_s: int, label: string, title: string}>,
     *   has_transcript: bool,
     *   duration_s: ?int,
     *   thumbnail_url: ?string,
     *   message: string
     * }
     */
    public function importToConversation(
        ConversationEntity $conversation,
        string $rawUrl,
        string $strategy = self::STRATEGY_AUTO,
    ): array {
        $info = self::classify($rawUrl);
        $strategy = in_array($strategy, self::STRATEGIES, true) ? $strategy : self::STRATEGY_AUTO;

        // Explicit Use Case 3: Chaptered embed (no video download)
        if ($strategy === self::STRATEGY_EMBED) {
            if (!$info['supports_embed']) {
                throw new RuntimeException('Le mode lecteur intégré chapitré est disponible uniquement pour YouTube, Vimeo et Loom.');
            }

            return $this->importAsChapteredEmbed($conversation, $info, fallbackUsed: false, fallbackReason: null);
        }

        // Use Case 1: Direct video file, Google Drive, SharePoint/OneDrive/Dropbox
        if (in_array($info['source'], [self::SOURCE_DIRECT, self::SOURCE_GDRIVE, self::SOURCE_CLOUD], true)) {
            return $this->importViaDirectDownload($conversation, $info);
        }

        // Loom: try transcoded direct MP4 first, then yt-dlp, then clean embed fallback
        if ($info['source'] === self::SOURCE_LOOM) {
            try {
                $directMp4 = $this->resolveLoomDirectVideoUrl($info['platform_id'] ?? '');
                if ($directMp4 !== null) {
                    $meta = $this->fetchExternalVideoMetadata($info['canonical_url']);

                    return $this->importViaDirectDownload($conversation, [
                        ...$info,
                        'canonical_url' => $directMp4,
                    ], $meta['title']);
                }
            } catch (Throwable) {
                // Fall through to yt-dlp / embed fallback below.
            }
        }

        // Use Case 2: YouTube / Vimeo / Loom best-effort download via yt-dlp -> full Vision + Studio montage
        $fallbackReason = null;
        try {
            return $this->importViaYtDlp($conversation, $info);
        } catch (RuntimeException $e) {
            $fallbackReason = $this->classifyYtDlpError($e->getMessage());
            if ($fallbackReason === 'private_or_unavailable') {
                throw new RuntimeException('Cette vidéo est privée, supprimée ou inaccessible. Vérifiez le lien ou déposez le fichier vidéo directement.');
            }
        }

        // Clean, zero-bypass fallback to Use Case 3 (chaptered embed) when YouTube/Vimeo blocks download or yt-dlp is absent.
        if ($info['supports_embed']) {
            return $this->importAsChapteredEmbed($conversation, $info, fallbackUsed: true, fallbackReason: $fallbackReason);
        }

        throw new RuntimeException('Impossible de récupérer cette vidéo depuis ce lien. Déposez le fichier vidéo directement dans le chat.');
    }

    /**
     * Public metadata, chapters, and public caption extractor for YouTube / Vimeo / Loom.
     * Also reused by WorkspaceKnowledge when a creator adds a video link to the Knowledge Base.
     *
     * @return array{
     *   source: string,
     *   platform_id: ?string,
     *   canonical_url: string,
     *   embed: array{kind: string, url: ?string},
     *   title: string,
     *   author: ?string,
     *   duration_s: ?int,
     *   thumbnail_url: ?string,
     *   description: string,
     *   chapters: list<array{start_s: int, label: string, title: string}>,
     *   transcript: list<array{start_s: int, label: string, text: string}>,
     *   transcript_language: ?string
     * }
     */
    public function fetchExternalVideoMetadata(string $rawUrl): array
    {
        $info = self::classify($rawUrl);
        if (!$info['supports_embed']) {
            throw new RuntimeException('Cette URL ne correspond pas à une plateforme vidéo embarquable.');
        }

        $oembed = $this->fetchOEmbed($info['source'], $info['canonical_url']);
        $title = trim((string) ($oembed['title'] ?? ''));
        $author = isset($oembed['author_name']) && is_string($oembed['author_name']) && trim($oembed['author_name']) !== ''
            ? trim($oembed['author_name'])
            : null;
        $thumbnail = isset($oembed['thumbnail_url']) && is_string($oembed['thumbnail_url']) && str_starts_with($oembed['thumbnail_url'], 'https://')
            ? $oembed['thumbnail_url']
            : null;
        $duration = isset($oembed['duration']) && is_numeric($oembed['duration']) ? (int) $oembed['duration'] : null;
        $description = isset($oembed['description']) && is_string($oembed['description']) ? trim($oembed['description']) : '';
        $chapters = [];
        $transcript = [];
        $transcriptLanguage = null;

        if ($info['source'] === self::SOURCE_YOUTUBE) {
            $yt = $this->fetchYouTubePageDetails($info['canonical_url']);
            if ($title === '' && $yt['title'] !== '') {
                $title = $yt['title'];
            }
            if ($author === null && $yt['author'] !== null) {
                $author = $yt['author'];
            }
            if ($duration === null && $yt['duration_s'] !== null) {
                $duration = $yt['duration_s'];
            }
            if ($yt['description'] !== '') {
                $description = $yt['description'];
            }
            $chapters = $yt['chapters'];
            $transcript = $yt['transcript'];
            $transcriptLanguage = $yt['transcript_language'];
        }

        if ($chapters === [] && $description !== '') {
            $chapters = self::extractChaptersFromDescription($description, $duration);
        }

        if ($title === '') {
            $title = match ($info['source']) {
                self::SOURCE_YOUTUBE => 'Vidéo YouTube',
                self::SOURCE_VIMEO => 'Vidéo Vimeo',
                self::SOURCE_LOOM => 'Vidéo Loom',
                default => 'Vidéo externe',
            };
        }

        return [
            'source' => $info['source'],
            'platform_id' => $info['platform_id'],
            'canonical_url' => $info['canonical_url'],
            'embed' => $info['embed'],
            'title' => mb_substr($title, 0, 200),
            'author' => $author !== null ? mb_substr($author, 0, 120) : null,
            'duration_s' => $duration,
            'thumbnail_url' => $thumbnail,
            'description' => mb_substr($description, 0, 8000),
            'chapters' => $chapters,
            'transcript' => $transcript,
            'transcript_language' => $transcriptLanguage,
        ];
    }

    /**
     * Parses timestamped chapters from a video description (e.g. `00:00 Introduction`, `2:15 - Réglage`).
     *
     * @return list<array{start_s: int, label: string, title: string}>
     */
    public static function extractChaptersFromDescription(string $description, ?int $durationSeconds = null): array
    {
        $lines = preg_split('/\R/u', $description) ?: [];
        $found = [];
        $seen = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            // Match timestamp at start or end of line: "00:00 Intro", "(01:23) Etape", "Intro - 02:45"
            $seconds = null;
            $title = '';
            if (preg_match('/^(?:[-•*]\s*)?[\[(]?(\d{1,2}:\d{2}(?::\d{2})?)[\])]?\s*(?:[-–—:|]\s*)?(.+)$/u', $trimmed, $m) === 1) {
                $seconds = self::parseTimestampSeconds($m[1]);
                $title = trim($m[2]);
            } elseif (preg_match('/^(.+?)\s*(?:[-–—:|]\s*)?[\[(]?(\d{1,2}:\d{2}(?::\d{2})?)[\])]?$/u', $trimmed, $m) === 1) {
                $seconds = self::parseTimestampSeconds($m[2]);
                $title = trim($m[1]);
            }

            if ($seconds === null || $title === '' || mb_strlen($title) > 140) {
                continue;
            }
            if ($durationSeconds !== null && $durationSeconds > 0 && $seconds >= $durationSeconds) {
                continue;
            }
            if (isset($seen[$seconds])) {
                continue;
            }
            $seen[$seconds] = true;
            $found[] = [
                'start_s' => $seconds,
                'label' => self::formatClock($seconds),
                'title' => trim($title, " \t-–—:|"),
            ];
        }

        if (count($found) < 2) {
            return [];
        }

        usort($found, static fn(array $a, array $b): int => $a['start_s'] <=> $b['start_s']);

        return array_slice($found, 0, 40);
    }

    /**
     * Parses YouTube timedtext XML (`<text start="..." dur="...">` or `<p t="..." d="...">`) into timestamped lines.
     *
     * @return list<array{start_s: int, label: string, text: string}>
     */
    public static function parseTimedTextXml(string $xml): array
    {
        if (trim($xml) === '') {
            return [];
        }

        $entries = [];
        // Format 1: standard timedtext `<text start="12.34" dur="3.5">...</text>`
        if (preg_match_all('/<text\b[^>]*\bstart="([0-9.]+)"[^>]*>(.*?)<\/text>/si', $xml, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $m) {
                $text = self::cleanCaptionText($m[2]);
                if ($text === '') {
                    continue;
                }
                $sec = max(0, (int) floor((float) $m[1]));
                $entries[] = ['start_s' => $sec, 'label' => self::formatClock($sec), 'text' => $text];
            }
        } elseif (preg_match_all('/<p\b[^>]*\bt="(\d+)"[^>]*>(.*?)<\/p>/si', $xml, $matches, PREG_SET_ORDER) > 0) {
            // Format 2: srv3 `<p t="12340" d="3500"><s>...</s></p>`
            foreach ($matches as $m) {
                $text = self::cleanCaptionText($m[2]);
                if ($text === '') {
                    continue;
                }
                $sec = max(0, (int) floor(((int) $m[1]) / 1000));
                $entries[] = ['start_s' => $sec, 'label' => self::formatClock($sec), 'text' => $text];
            }
        }

        if ($entries === []) {
            return [];
        }

        // Merge tiny subtitle fragments into readable ~15-second blocks for crisp LLM & RAG context.
        $merged = [];
        $bucketStart = $entries[0]['start_s'];
        $bucketTexts = [];
        foreach ($entries as $entry) {
            if ($bucketTexts !== [] && ($entry['start_s'] - $bucketStart) >= 15) {
                $merged[] = [
                    'start_s' => $bucketStart,
                    'label' => self::formatClock($bucketStart),
                    'text' => implode(' ', $bucketTexts),
                ];
                $bucketStart = $entry['start_s'];
                $bucketTexts = [];
            }
            $bucketTexts[] = $entry['text'];
        }
        if ($bucketTexts !== []) {
            $merged[] = [
                'start_s' => $bucketStart,
                'label' => self::formatClock($bucketStart),
                'text' => implode(' ', $bucketTexts),
            ];
        }

        return array_slice($merged, 0, 400);
    }

    /**
     * Normalizes SharePoint / OneDrive / Dropbox share links into direct-download URLs.
     */
    public static function normalizeCloudDownloadUrl(string $url, string $host): string
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $url;
        }
        parse_str((string) ($parts['query'] ?? ''), $query);

        if ($host === 'dropbox.com' || str_ends_with($host, '.dropbox.com')) {
            $query['dl'] = '1';
        } elseif (str_ends_with($host, '.sharepoint.com') || $host === 'onedrive.live.com') {
            $query['download'] = '1';
        } else {
            return $url;
        }

        $rebuilt = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? $host);
        if (isset($parts['port'])) {
            $rebuilt .= ':' . $parts['port'];
        }
        $rebuilt .= (string) ($parts['path'] ?? '');
        if ($query !== []) {
            $rebuilt .= '?' . http_build_query($query);
        }

        return $rebuilt;
    }

    /**
     * Formats an external video metadata bundle into a readable Markdown dossier for the chat agent or RAG.
     *
     * @param array{
     *   source: string,
     *   platform_id: ?string,
     *   canonical_url: string,
     *   embed: array{kind: string, url: ?string},
     *   title: string,
     *   author: ?string,
     *   duration_s: ?int,
     *   thumbnail_url: ?string,
     *   description: string,
     *   chapters: list<array{start_s: int, label: string, title: string}>,
     *   transcript: list<array{start_s: int, label: string, text: string}>,
     *   transcript_language: ?string
     * } $meta
     */
    public static function formatEmbedDossier(array $meta, bool $fallbackUsed = false, ?string $fallbackReason = null): string
    {
        $platformLabel = match ($meta['source']) {
            self::SOURCE_YOUTUBE => 'YouTube',
            self::SOURCE_VIMEO => 'Vimeo',
            self::SOURCE_LOOM => 'Loom',
            default => 'Vidéo externe',
        };

        $lines = [
            "# {$meta['title']}",
            '',
            "- **Source** : {$platformLabel} (lecteur intégré chapitré, sans téléchargement)",
            "- **URL source** : {$meta['canonical_url']}",
        ];
        if (is_string($meta['embed']['url'] ?? null) && $meta['embed']['url'] !== '') {
            $lines[] = "- **Lecteur embarqué** : {$meta['embed']['url']}";
        }
        if ($meta['author'] !== null) {
            $lines[] = "- **Auteur / Chaîne** : {$meta['author']}";
        }
        if ($meta['duration_s'] !== null && $meta['duration_s'] > 0) {
            $lines[] = '- **Durée** : ' . self::formatClock($meta['duration_s']);
        }
        if ($fallbackUsed) {
            $reasonText = match ($fallbackReason) {
                'youtube_restricted' => 'la plateforme a restreint le téléchargement serveur (protection anti-bot ou restriction d’accès)',
                'too_large' => 'la vidéo dépasse la limite de téléchargement direct (500 Mo)',
                default => 'le téléchargement vidéo direct n’est pas disponible sur ce lien',
            };
            $lines[] = "- **Mode automatique** : bascule automatique en lecteur chapitré car {$reasonText}.";
        }

        if ($meta['chapters'] !== []) {
            $lines[] = '';
            $lines[] = '## Chapitres détectés';
            foreach ($meta['chapters'] as $ch) {
                $lines[] = "- `[{$ch['label']}]` {$ch['title']}";
            }
        }

        if ($meta['description'] !== '') {
            $lines[] = '';
            $lines[] = '## Description';
            $lines[] = mb_substr($meta['description'], 0, 2500);
        }

        if ($meta['transcript'] !== []) {
            $langNote = $meta['transcript_language'] !== null ? " ({$meta['transcript_language']})" : '';
            $lines[] = '';
            $lines[] = "## Sous-titres / Transcription horodatée{$langNote}";
            $chars = 0;
            foreach ($meta['transcript'] as $entry) {
                $row = "[{$entry['label']}] {$entry['text']}";
                $chars += mb_strlen($row) + 1;
                if ($chars > 45000) {
                    $lines[] = '… (transcription tronquée pour concision)';
                    break;
                }
                $lines[] = $row;
            }
        } else {
            $lines[] = '';
            $lines[] = '## Sous-titres';
            $lines[] = 'Aucun sous-titre public n’a pu être extrait automatiquement pour cette vidéo.';
        }

        $lines[] = '';
        $lines[] = '## Instructions pour l’agent DemoBox';
        $lines[] = '- Cette vidéo est en mode **lecteur intégré chapitré** (sans montage vidéo studio ni voix off mixée).';
        $lines[] = '- Pour l’intégrer dans une formation via `build_course` ou `manage_course_lessons`, crée une leçon de type `link` avec `url: "' . $meta['canonical_url'] . '"` et passe un tableau `chapters` (ou `body` Markdown contenant des lignes `[mm:ss] Titre — description`) afin que les apprenants puissent sauter directement à chaque moment clé dans le lecteur embarqué.';
        $lines[] = '- Tu peux aussi compléter le module avec une fiche récapitulative (`type: "text"`) et un quiz (`type: "quiz"`) basés sur le contenu ci-dessus.';
        $lines[] = '- Si le créateur souhaite un vrai montage vidéo DemoBox (voix off, zooms, floutages, captures HD annotées), invite-le à déposer le fichier MP4 directement dans le chat.';

        return implode("\n", $lines);
    }

    /**
     * @param array{url:string,source:string,platform_id:?string,canonical_url:string,embed:array{kind:string,url:?string},supports_embed:bool,default_strategy:string} $info
     */
    private function importViaDirectDownload(ConversationEntity $conversation, array $info, ?string $preferredTitle = null): array
    {
        $downloadUrl = $info['canonical_url'];
        $tmp = $this->createTempVideoPath('mp4');

        try {
            $dl = $this->streamUrlToFile($downloadUrl, $tmp, $info['source'] === self::SOURCE_GDRIVE);
            $facts = $this->probeAndValidateVideo($tmp);

            $fileName = $this->deriveFileName($preferredTitle, $dl['filename'], $downloadUrl, $dl['media_type']);
            $mediaType = str_starts_with($dl['media_type'], 'video/') ? $dl['media_type'] : 'video/mp4';

            $attachment = $this->attachments->storeFromLocalFile($conversation, $tmp, $fileName, $mediaType);
            $durationS = $facts['duration'] !== null ? (int) round($facts['duration']) : null;
            $title = pathinfo($fileName, PATHINFO_FILENAME) ?: $fileName;

            return [
                'attachment' => $attachment,
                'mode' => 'video_file',
                'source' => $info['source'],
                'fallback_used' => false,
                'fallback_reason' => null,
                'title' => $title,
                'embed' => ['kind' => 'page', 'url' => null],
                'chapters' => [],
                'has_transcript' => false,
                'duration_s' => $durationS,
                'thumbnail_url' => null,
                'message' => 'Vidéo importée et prête pour le visionnage IA et le montage studio.',
            ];
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Best-effort download via `yt-dlp` (shell-free array `proc_open`, strict canonical URL, no bypass).
     *
     * @param array{url:string,source:string,platform_id:?string,canonical_url:string,embed:array{kind:string,url:?string},supports_embed:bool,default_strategy:string} $info
     */
    private function importViaYtDlp(ConversationEntity $conversation, array $info): array
    {
        $binary = $this->resolveYtDlpBinary();
        if ($binary === null) {
            throw new RuntimeException('downloader_unavailable');
        }

        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'demobox_yt_' . bin2hex(random_bytes(8));
        if (!@mkdir($workDir, 0700, true)) {
            throw new RuntimeException('Impossible de préparer le répertoire temporaire.');
        }

        try {
            $outputTemplate = $workDir . DIRECTORY_SEPARATOR . 'video.%(ext)s';
            $cmd = [
                $binary,
                '--no-playlist',
                '--no-exec',
                '--no-config',
                '--no-warnings',
                '--no-progress',
                '--socket-timeout', '20',
                '--max-filesize', (string) self::MAX_DOWNLOAD_BYTES,
                '--print-json',
                '-f', 'bv*[ext=mp4][height<=1080]+ba[ext=m4a]/b[ext=mp4][height<=1080]/best[height<=1080]/best',
                '--merge-output-format', 'mp4',
                '-o', $outputTemplate,
                '--',
                $info['canonical_url'],
            ];

            [$exitCode, $stdout, $stderr] = $this->runProcess($cmd, self::YT_DLP_TIMEOUT_SECONDS);
            if ($exitCode !== 0) {
                throw new RuntimeException(trim($stderr) !== '' ? trim($stderr) : "yt-dlp exit {$exitCode}");
            }

            $files = glob($workDir . DIRECTORY_SEPARATOR . 'video.*') ?: [];
            $videoPath = null;
            foreach ($files as $candidate) {
                $ext = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
                if (in_array($ext, self::VIDEO_EXTENSIONS, true) && is_file($candidate) && filesize($candidate) > 0) {
                    $videoPath = $candidate;
                    break;
                }
            }
            if ($videoPath === null) {
                throw new RuntimeException('yt-dlp n’a produit aucun fichier vidéo exploitable.');
            }
            if ((int) filesize($videoPath) > self::MAX_DOWNLOAD_BYTES) {
                throw new RuntimeException('File is larger than max-filesize');
            }

            $facts = $this->probeAndValidateVideo($videoPath);

            // Parse optional title from `--print-json` last JSON line.
            $title = '';
            foreach (array_reverse(preg_split('/\R/', trim($stdout)) ?: []) as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded) && is_string($decoded['title'] ?? null) && trim($decoded['title']) !== '') {
                    $title = trim($decoded['title']);
                    break;
                }
            }
            if ($title === '') {
                $title = match ($info['source']) {
                    self::SOURCE_YOUTUBE => 'Vidéo YouTube',
                    self::SOURCE_VIMEO => 'Vidéo Vimeo',
                    self::SOURCE_LOOM => 'Vidéo Loom',
                    default => 'Vidéo importée',
                };
            }

            $ext = strtolower(pathinfo($videoPath, PATHINFO_EXTENSION)) ?: 'mp4';
            $fileName = self::sanitizeFileName($title, $ext);
            $mime = match ($ext) {
                'webm' => 'video/webm',
                'mov' => 'video/quicktime',
                'mkv' => 'video/x-matroska',
                default => 'video/mp4',
            };

            $attachment = $this->attachments->storeFromLocalFile($conversation, $videoPath, $fileName, $mime);
            $durationS = $facts['duration'] !== null ? (int) round($facts['duration']) : null;

            return [
                'attachment' => $attachment,
                'mode' => 'video_file',
                'source' => $info['source'],
                'fallback_used' => false,
                'fallback_reason' => null,
                'title' => $title,
                'embed' => $info['embed'],
                'chapters' => [],
                'has_transcript' => false,
                'duration_s' => $durationS,
                'thumbnail_url' => null,
                'message' => 'Vidéo importée avec succès — prête pour le visionnage complet et le montage studio.',
            ];
        } finally {
            foreach (glob($workDir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($workDir);
        }
    }

    /**
     * Use Case 3: Chaptered embed mode (zero video download, oEmbed + public chapters + public captions).
     *
     * @param array{url:string,source:string,platform_id:?string,canonical_url:string,embed:array{kind:string,url:?string},supports_embed:bool,default_strategy:string} $info
     */
    private function importAsChapteredEmbed(
        ConversationEntity $conversation,
        array $info,
        bool $fallbackUsed,
        ?string $fallbackReason,
    ): array {
        $meta = $this->fetchExternalVideoMetadata($info['canonical_url']);
        $dossier = self::formatEmbedDossier($meta, $fallbackUsed, $fallbackReason);

        $payload = [
            'mode' => 'embed_chapters',
            'source' => $meta['source'],
            'platform_id' => $meta['platform_id'],
            'canonical_url' => $meta['canonical_url'],
            'embed' => $meta['embed'],
            'title' => $meta['title'],
            'author' => $meta['author'],
            'duration_s' => $meta['duration_s'],
            'thumbnail_url' => $meta['thumbnail_url'],
            'chapters' => $meta['chapters'],
            'has_transcript' => $meta['transcript'] !== [],
            'transcript_language' => $meta['transcript_language'],
            'fallback_used' => $fallbackUsed,
            'fallback_reason' => $fallbackReason,
        ];

        $attachment = $this->attachments->storeVideoLink(
            $conversation,
            $meta['title'],
            $payload,
            $dossier,
        );

        $msg = $fallbackUsed
            ? 'Téléchargement restreint sur ce lien : vidéo importée en mode lecteur chapitré (prête pour créer une leçon embarquée, un résumé et un quiz).'
            : 'Vidéo liée en mode lecteur chapitré (sans téléchargement) — prête pour générer chapitres, fiche et quiz.';

        return [
            'attachment' => $attachment,
            'mode' => 'embed_chapters',
            'source' => $meta['source'],
            'fallback_used' => $fallbackUsed,
            'fallback_reason' => $fallbackReason,
            'title' => $meta['title'],
            'embed' => $meta['embed'],
            'chapters' => $meta['chapters'],
            'has_transcript' => $meta['transcript'] !== [],
            'duration_s' => $meta['duration_s'],
            'thumbnail_url' => $meta['thumbnail_url'],
            'message' => $msg,
        ];
    }

    /**
     * Streams a remote HTTPS URL to a local file with full SSRF/size/timeout guards.
     * Supports Google Drive's standard large-file confirmation hop.
     *
     * @return array{media_type: string, filename: ?string, bytes: int}
     */
    private function streamUrlToFile(string $url, string $destPath, bool $allowGdriveConfirm, int $depth = 0): array
    {
        $client = $this->http
            ->withHttpsOnly()
            ->withMaxBytes(self::MAX_DOWNLOAD_BYTES)
            ->withMaxDuration(self::DOWNLOAD_TIMEOUT_SECONDS)
            ->withIdleTimeout(45.0);

        $req = $this->requests->createRequest('GET', $url)
            ->withHeader('User-Agent', self::USER_AGENT)
            ->withHeader('Accept', 'video/*,application/octet-stream,*/*;q=0.5');

        try {
            $stream = $client->sendStreaming($req);
        } catch (ResponseTooLargeException) {
            throw new RuntimeException('La vidéo distante dépasse la limite autorisée (500 Mo). Déposez le fichier directement dans le chat (jusqu’à 2 Go).');
        } catch (Throwable $e) {
            throw new RuntimeException('Impossible de joindre ce lien vidéo. Vérifiez qu’il s’ouvre sans connexion, ou déposez le fichier directement dans le chat.', 0, $e);
        }

        $status = $stream->getStatusCode();
        if ($status === 401 || $status === 403) {
            $stream->cancel();
            throw new RuntimeException('Ce lien nécessite une connexion ou n’est pas en accès public. Activez le partage public ou déposez le fichier vidéo directement.');
        }
        if ($status < 200 || $status >= 300) {
            $stream->cancel();
            throw new RuntimeException("Le serveur distant a répondu HTTP {$status}. Vérifiez que le lien est public et valide.");
        }

        $mediaType = $stream->getMediaType();
        $disposition = $stream->getHeaderLine('content-disposition');
        $filename = self::parseContentDispositionFilename($disposition);

        // If the remote server sent HTML (e.g. Google Drive large-file confirm page OR a login page)
        if (str_contains($mediaType, 'text/html') || str_contains($mediaType, 'application/xhtml')) {
            $html = '';
            foreach ($stream->chunks() as $chunk) {
                $html .= $chunk;
                if (strlen($html) > 256 * 1024) {
                    $stream->cancel();
                    break;
                }
            }
            if ($allowGdriveConfirm && $depth === 0) {
                $confirmUrl = self::extractGoogleDriveConfirmUrl($html);
                if ($confirmUrl !== null) {
                    return $this->streamUrlToFile($confirmUrl, $destPath, allowGdriveConfirm: false, depth: 1);
                }
            }
            throw new RuntimeException('Ce lien renvoie une page web (connexion requise ou lien non direct) et non un fichier vidéo. Vérifiez le partage public ou déposez la vidéo directement.');
        }

        $out = fopen($destPath, 'wb');
        if ($out === false) {
            $stream->cancel();
            throw new RuntimeException('Impossible d’écrire le fichier vidéo temporaire.');
        }

        $bytes = 0;
        try {
            foreach ($stream->chunks() as $chunk) {
                if ($chunk !== '') {
                    fwrite($out, $chunk);
                    $bytes += strlen($chunk);
                }
            }
        } catch (ResponseTooLargeException) {
            throw new RuntimeException('La vidéo distante dépasse la limite autorisée (500 Mo). Déposez le fichier directement dans le chat (jusqu’à 2 Go).');
        } finally {
            fclose($out);
        }

        if ($bytes === 0) {
            throw new RuntimeException('Le fichier téléchargé depuis ce lien est vide.');
        }

        return [
            'media_type' => $mediaType !== '' ? $mediaType : 'application/octet-stream',
            'filename' => $filename,
            'bytes' => $bytes,
        ];
    }

    /**
     * Validates that a downloaded file is a real video stream using ffprobe/ffmpeg.
     *
     * @return array{duration:?float,size:?string,fps:?float,has_audio:bool,cuts:list<float>}
     */
    private function probeAndValidateVideo(string $localPath): array
    {
        $facts = $this->inspector->probeQuick($localPath);
        $hasVideoDim = is_string($facts['size']) && $facts['size'] !== '';
        $hasDuration = $facts['duration'] !== null && $facts['duration'] > 0.0;
        if (!$hasVideoDim && !$hasDuration) {
            throw new RuntimeException('Le lien ne pointe pas vers une vidéo lisible (MP4, MOV, WebM, MKV…). Vérifiez l’adresse ou déposez le fichier directement.');
        }

        return $facts;
    }

    /**
     * Resolves a Loom public share ID to its direct MP4 URL if exposed publicly.
     */
    private function resolveLoomDirectVideoUrl(string $loomId): ?string
    {
        if ($loomId === '') {
            return null;
        }
        $client = $this->http
            ->withHttpsOnly()
            ->withMaxBytes(self::MAX_META_BYTES)
            ->withMaxDuration(self::META_TIMEOUT_SECONDS);

        // Loom exposes public transcoded URL JSON for public shares
        try {
            $req = $this->requests->createRequest('POST', "https://www.loom.com/api/campaigns/sessions/{$loomId}/transcoded-url")
                ->withHeader('User-Agent', self::USER_AGENT)
                ->withHeader('Accept', 'application/json');
            $res = $client->sendRequest($req);
            if ($res->getStatusCode() >= 200 && $res->getStatusCode() < 300) {
                $decoded = json_decode((string) $res->getBody(), true);
                if (is_array($decoded) && is_string($decoded['url'] ?? null) && str_starts_with($decoded['url'], 'https://')) {
                    return $decoded['url'];
                }
            }
        } catch (Throwable) {
            // Fall through to og:video inspection.
        }

        try {
            $req = $this->requests->createRequest('GET', "https://www.loom.com/share/{$loomId}")
                ->withHeader('User-Agent', self::USER_AGENT);
            $res = $client->sendRequest($req);
            if ($res->getStatusCode() >= 200 && $res->getStatusCode() < 300) {
                $html = (string) $res->getBody();
                if (preg_match('/<meta[^>]+property="og:video(?::secure_url)?"[^>]+content="(https:\/\/[^"]+)"/i', $html, $m) === 1) {
                    return html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Official oEmbed lookup (YouTube, Vimeo, Loom) — reliable even from datacenter IPs.
     *
     * @return array<string,mixed>
     */
    private function fetchOEmbed(string $source, string $canonicalUrl): array
    {
        $endpoint = match ($source) {
            self::SOURCE_YOUTUBE => 'https://www.youtube.com/oembed?url=' . rawurlencode($canonicalUrl) . '&format=json',
            self::SOURCE_VIMEO => 'https://vimeo.com/api/oembed.json?url=' . rawurlencode($canonicalUrl),
            self::SOURCE_LOOM => 'https://www.loom.com/v1/oembed?url=' . rawurlencode($canonicalUrl),
            default => null,
        };
        if ($endpoint === null) {
            return [];
        }

        try {
            $client = $this->http
                ->withHttpsOnly()
                ->withMaxBytes(256 * 1024)
                ->withMaxDuration(self::META_TIMEOUT_SECONDS);
            $req = $this->requests->createRequest('GET', $endpoint)
                ->withHeader('User-Agent', self::USER_AGENT)
                ->withHeader('Accept', 'application/json');
            $res = $client->sendRequest($req);
            if ($res->getStatusCode() === 401 || $res->getStatusCode() === 403 || $res->getStatusCode() === 404) {
                throw new RuntimeException('Cette vidéo est privée ou introuvable sur la plateforme.');
            }
            if ($res->getStatusCode() >= 200 && $res->getStatusCode() < 300) {
                $decoded = json_decode((string) $res->getBody(), true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        } catch (RuntimeException $e) {
            throw $e;
        } catch (Throwable) {
            return [];
        }

        return [];
    }

    /**
     * Fetches public YouTube watch page metadata (duration, description chapters, public caption tracks).
     * Never fails the embed import if YouTube serves a consent page without captions.
     *
     * @return array{
     *   title: string,
     *   author: ?string,
     *   duration_s: ?int,
     *   description: string,
     *   chapters: list<array{start_s: int, label: string, title: string}>,
     *   transcript: list<array{start_s: int, label: string, text: string}>,
     *   transcript_language: ?string
     * }
     */
    private function fetchYouTubePageDetails(string $canonicalUrl): array
    {
        $empty = [
            'title' => '',
            'author' => null,
            'duration_s' => null,
            'description' => '',
            'chapters' => [],
            'transcript' => [],
            'transcript_language' => null,
        ];

        try {
            $client = $this->http
                ->withHttpsOnly()
                ->withMaxBytes(self::MAX_META_BYTES)
                ->withMaxDuration(self::META_TIMEOUT_SECONDS);
            $req = $this->requests->createRequest('GET', $canonicalUrl . '&hl=fr')
                ->withHeader('User-Agent', self::USER_AGENT)
                ->withHeader('Accept-Language', 'fr-FR,fr;q=0.9,en;q=0.8');
            $res = $client->sendRequest($req);
            if ($res->getStatusCode() < 200 || $res->getStatusCode() >= 300) {
                return $empty;
            }
            $html = (string) $res->getBody();
        } catch (Throwable) {
            return $empty;
        }

        $player = self::extractAssignedJsonObject($html, 'ytInitialPlayerResponse');
        if (!is_array($player)) {
            return $empty;
        }

        $details = is_array($player['videoDetails'] ?? null) ? $player['videoDetails'] : [];
        $title = is_string($details['title'] ?? null) ? trim($details['title']) : '';
        $author = is_string($details['author'] ?? null) && trim($details['author']) !== '' ? trim($details['author']) : null;
        $duration = isset($details['lengthSeconds']) && is_numeric($details['lengthSeconds']) ? (int) $details['lengthSeconds'] : null;
        $description = is_string($details['shortDescription'] ?? null) ? trim($details['shortDescription']) : '';
        $chapters = self::extractChaptersFromDescription($description, $duration);

        $transcript = [];
        $transcriptLang = null;
        $tracks = $player['captions']['playerCaptionsTracklistRenderer']['captionTracks'] ?? null;
        if (is_array($tracks) && $tracks !== []) {
            $chosen = self::pickBestCaptionTrack($tracks);
            if ($chosen !== null) {
                $transcriptLang = $chosen['lang'];
                $transcript = $this->fetchCaptionTrack($chosen['url']);
            }
        }

        return [
            'title' => $title,
            'author' => $author,
            'duration_s' => $duration,
            'description' => $description,
            'chapters' => $chapters,
            'transcript' => $transcript,
            'transcript_language' => $transcript !== [] ? $transcriptLang : null,
        ];
    }

    /**
     * Picks the cleanest public caption track (preferring FR -> EN -> any; manual over auto-generated).
     *
     * @param array<int,mixed> $tracks
     * @return array{url: string, lang: string}|null
     */
    public static function pickBestCaptionTrack(array $tracks): ?array
    {
        $candidates = [];
        foreach ($tracks as $track) {
            if (!is_array($track) || !is_string($track['baseUrl'] ?? null)) {
                continue;
            }
            $baseUrl = $track['baseUrl'];
            if (!str_starts_with($baseUrl, 'https://')) {
                continue;
            }
            $lang = strtolower(trim((string) ($track['languageCode'] ?? '')));
            $isAsr = ($track['kind'] ?? null) === 'asr';
            $score = 0;
            if ($lang === 'fr' || str_starts_with($lang, 'fr-')) {
                $score += 100;
            } elseif ($lang === 'en' || str_starts_with($lang, 'en-')) {
                $score += 50;
            } else {
                $score += 10;
            }
            if (!$isAsr) {
                $score += 20;
            }
            $candidates[] = ['score' => $score, 'url' => $baseUrl, 'lang' => $lang ?: 'und'];
        }

        if ($candidates === []) {
            return null;
        }
        usort($candidates, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);

        return ['url' => $candidates[0]['url'], 'lang' => $candidates[0]['lang']];
    }

    /**
     * Fetches and parses a public YouTube timedtext caption URL.
     *
     * @return list<array{start_s: int, label: string, text: string}>
     */
    private function fetchCaptionTrack(string $baseUrl): array
    {
        try {
            $client = $this->http
                ->withHttpsOnly()
                ->withMaxBytes(2 * 1024 * 1024)
                ->withMaxDuration(15.0);
            $req = $this->requests->createRequest('GET', $baseUrl)
                ->withHeader('User-Agent', self::USER_AGENT);
            $res = $client->sendRequest($req);
            if ($res->getStatusCode() < 200 || $res->getStatusCode() >= 300) {
                return [];
            }

            return self::parseTimedTextXml((string) $res->getBody());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Extracts a balanced JSON object assigned to a JS variable in HTML (e.g. `var ytInitialPlayerResponse = {...};`).
     *
     * @return array<string,mixed>|null
     */
    public static function extractAssignedJsonObject(string $html, string $varName): ?array
    {
        $pattern = '/\b' . preg_quote($varName, '/') . '\s*=\s*\{/';
        if (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $start = $m[0][1] + strlen($m[0][0]) - 1;
        $len = strlen($html);
        $depth = 0;
        $inString = false;
        $escaped = false;
        $maxScan = min($len, $start + 1_500_000);

        for ($i = $start; $i < $maxScan; $i++) {
            $ch = $html[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($ch === '\\') {
                    $escaped = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    $slice = substr($html, $start, $i - $start + 1);
                    $decoded = json_decode($slice, true);

                    return is_array($decoded) ? $decoded : null;
                }
            }
        }

        return null;
    }

    /**
     * Extracts Google Drive's standard download confirmation URL when Drive serves an interstitial for large files.
     */
    public static function extractGoogleDriveConfirmUrl(string $html): ?string
    {
        if (preg_match('/<form[^>]+id="download-form"[^>]+action="(https:\/\/drive\.usercontent\.google\.com\/download[^"]*)"[^>]*>(.*?)<\/form>/si', $html, $m) === 1) {
            $action = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $formHtml = $m[2];
            $params = [];
            if (preg_match_all('/<input[^>]+type="hidden"[^>]*>/i', $formHtml, $inputs) > 0) {
                foreach ($inputs[0] as $tag) {
                    if (
                        preg_match('/name="([^"]+)"/i', $tag, $nm) === 1
                        && preg_match('/value="([^"]*)"/i', $tag, $vm) === 1
                    ) {
                        $params[$nm[1]] = html_entity_decode($vm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    }
                }
            }
            if (isset($params['id'])) {
                $sep = str_contains($action, '?') ? '&' : '?';

                return $action . $sep . http_build_query($params);
            }
        }

        if (preg_match('/href="(\/uc\?export=download[^"]+confirm=[^"]+)"/i', $html, $m) === 1) {
            return 'https://drive.google.com' . html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return null;
    }

    private function resolveYtDlpBinary(): ?string
    {
        $configured = trim((string) $this->ytDlpBinary);
        if ($configured !== '') {
            return is_executable($configured) ? $configured : null;
        }

        foreach (['/usr/local/bin/yt-dlp', '/usr/bin/yt-dlp'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        $envPath = getenv('PATH');
        if (is_string($envPath) && $envPath !== '') {
            $sep = DIRECTORY_SEPARATOR === '\\' ? ';' : ':';
            $names = DIRECTORY_SEPARATOR === '\\' ? ['yt-dlp.exe', 'yt-dlp'] : ['yt-dlp'];
            foreach (explode($sep, $envPath) as $dir) {
                $dir = trim($dir, " \t\"");
                if ($dir === '') {
                    continue;
                }
                foreach ($names as $name) {
                    $candidate = rtrim($dir, '\\/') . DIRECTORY_SEPARATOR . $name;
                    if (is_file($candidate) && (DIRECTORY_SEPARATOR === '\\' || is_executable($candidate))) {
                        return $candidate;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $cmd
     * @return array{0: int, 1: string, 2: string}
     */
    private function runProcess(array $cmd, int $timeoutSeconds): array
    {
        $spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = @proc_open($cmd, $spec, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('downloader_unavailable');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $timeoutSeconds;

        try {
            while (true) {
                $status = proc_get_status($proc);
                $chunkOut = stream_get_contents($pipes[1]);
                if (is_string($chunkOut) && $chunkOut !== '') {
                    $stdout .= $chunkOut;
                }
                $chunkErr = stream_get_contents($pipes[2]);
                if (is_string($chunkErr) && $chunkErr !== '') {
                    $stderr .= $chunkErr;
                }
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }
                if (microtime(true) > $deadline) {
                    @proc_terminate($proc);
                    throw new RuntimeException('Délai dépassé lors de la récupération de la vidéo.');
                }
                usleep(100_000);
            }
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            $closedCode = proc_close($proc);
        }

        $finalCode = ($exitCode ?? -1) >= 0 ? $exitCode : $closedCode;

        return [$finalCode, $stdout, $stderr];
    }

    private function classifyYtDlpError(string $message): string
    {
        $lower = strtolower($message);
        if (str_contains($lower, 'downloader_unavailable')) {
            return 'downloader_unavailable';
        }
        if (
            str_contains($lower, 'private video')
            || str_contains($lower, 'video unavailable')
            || str_contains($lower, 'has been removed')
            || str_contains($lower, 'does not exist')
        ) {
            return 'private_or_unavailable';
        }
        if (str_contains($lower, 'max-filesize') || str_contains($lower, 'larger than')) {
            return 'too_large';
        }
        if (
            str_contains($lower, 'confirm you’re not a bot')
            || str_contains($lower, "confirm you're not a bot")
            || str_contains($lower, 'sign in to confirm')
            || str_contains($lower, 'age')
            || str_contains($lower, 'http error 403')
            || str_contains($lower, 'http error 429')
        ) {
            return 'youtube_restricted';
        }

        return 'youtube_restricted';
    }

    private function deriveFileName(?string $preferredTitle, ?string $headerFilename, string $url, string $mediaType): string
    {
        $ext = match ($mediaType) {
            'video/webm' => 'webm',
            'video/quicktime' => 'mov',
            'video/x-matroska' => 'mkv',
            default => 'mp4',
        };

        if ($preferredTitle !== null && trim($preferredTitle) !== '') {
            return self::sanitizeFileName($preferredTitle, $ext);
        }
        if ($headerFilename !== null && trim($headerFilename) !== '') {
            $hExt = strtolower(pathinfo($headerFilename, PATHINFO_EXTENSION));
            $base = pathinfo($headerFilename, PATHINFO_FILENAME) ?: 'video';

            return self::sanitizeFileName($base, in_array($hExt, self::VIDEO_EXTENSIONS, true) ? $hExt : $ext);
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        $base = urldecode(basename($path));
        if ($base !== '' && $base !== 'uc' && $base !== 'download') {
            $uExt = strtolower(pathinfo($base, PATHINFO_EXTENSION));
            $uBase = pathinfo($base, PATHINFO_FILENAME) ?: 'video';

            return self::sanitizeFileName($uBase, in_array($uExt, self::VIDEO_EXTENSIONS, true) ? $uExt : $ext);
        }

        return 'video-importee.' . $ext;
    }

    private static function sanitizeFileName(string $base, string $ext): string
    {
        $clean = trim((string) preg_replace('/[^\p{L}\p{N}\s._-]+/u', ' ', $base));
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));
        if ($clean === '') {
            $clean = 'video-importee';
        }
        $clean = mb_substr($clean, 0, 120);

        return "{$clean}.{$ext}";
    }

    private static function parseContentDispositionFilename(string $header): ?string
    {
        if ($header === '') {
            return null;
        }
        if (preg_match("/filename\*=UTF-8''([^;\r\n]+)/i", $header, $m) === 1) {
            return basename(rawurldecode(trim($m[1], "\"' ")));
        }
        if (preg_match('/filename="([^"]+)"/i', $header, $m) === 1) {
            return basename(trim($m[1]));
        }
        if (preg_match('/filename=([^;\r\n]+)/i', $header, $m) === 1) {
            return basename(trim($m[1], "\"' "));
        }

        return null;
    }

    private static function cleanCaptionText(string $raw): string
    {
        $plain = strip_tags($raw);
        $decoded = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $decoded = html_entity_decode($decoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $decoded));
    }

    private static function parseTimestampSeconds(string $stamp): ?int
    {
        $parts = array_map('intval', explode(':', $stamp));
        if (count($parts) === 2) {
            [$m, $s] = $parts;
            if ($s >= 60) {
                return null;
            }

            return $m * 60 + $s;
        }
        if (count($parts) === 3) {
            [$h, $m, $s] = $parts;
            if ($m >= 60 || $s >= 60) {
                return null;
            }

            return $h * 3600 + $m * 60 + $s;
        }

        return null;
    }

    public static function formatClock(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return $h > 0
            ? sprintf('%d:%02d:%02d', $h, $m, $s)
            : sprintf('%02d:%02d', $m, $s);
    }

    private function createTempVideoPath(string $ext): string
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'demobox_urlvid_');
        $path = $base . '.' . $ext;
        @unlink($base);

        return $path;
    }
}
