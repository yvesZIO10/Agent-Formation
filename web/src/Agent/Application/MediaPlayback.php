<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Agent\Infrastructure\MediaStore;
use Conversation\Domain\Entities\ConversationEntity;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Shared\Domain\ProviderNames;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\Pdf\PdfText;
use Shared\Infrastructure\Pdf\StudioPdfRenderer;

/**
 * What the player of a video reads: its chapters (the steps of the filmed
 * version), the HLS playlists rewritten with segment links signed for a few
 * minutes, the key of the segments, and the subtitles (what the voice-over
 * says, or the comment of each step before it).
 */
class MediaPlayback
{
    /** A segment link lives five minutes: the player asks for a new playlist after. */
    public const LINK_SECONDS = 300;

    private const CLICKS = ['left_click' => 'Clic sur', 'double_click' => 'Double-clic sur', 'triple_click' => 'Triple-clic sur', 'right_click' => 'Clic droit sur'];

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private EncrypterInterface $encrypter,
        private StudioPdfRenderer $studioPdf,
        private CompanyLogos $logos,
    ) {
    }

    /** The latest active (non-candidate) video of a request, whatever its state. */
    public function ofRequest(TrainingRequestEntity $request): ?MediaAssetEntity
    {
        return $this->em->getRepository(MediaAssetEntity::class)->findOneBy(
            ['trainingRequest' => $request, 'reviewStatus' => null],
            ['createdAt' => 'DESC', 'id.value' => 'DESC'],
        );
    }

    /** What came of a production, in words for the agent. Null: it is being made, or waits for its creator. */
    public function outcome(TrainingRequestEntity $request): ?string
    {
        $video = $this->ofRequest($request);
        $seen = $video === null ? null : $this->summary($video);
        $reason = $request->getFailureReason();

        return self::isOver($request, $seen['progress'] ?? null)
            ? self::inWords($request->getStatus()->value, $seen, $reason === null ? null : ProviderNames::hide($reason))
            : null;
    }

    /**
     * Where a production is, in words for the agent. The codes mislead it: a film is `completed` from its first day, since
     * no workstation makes it.
     *
     * @param ?array<string,mixed> $video Its latest one, as summary() gives it.
     */
    public static function inWords(string $status, ?array $video, ?string $reason = null): string
    {
        $progress = $video['progress'] ?? null;

        return match ($progress['film']['stage'] ?? $progress['phase'] ?? null) {
            FilmJobs::PLAN => 'scénario demandé à l\'atelier, pas encore écrit : rien n\'est à relire',
            FilmJobs::REVIEW => 'le scénario est écrit : le créateur le relit et le valide dans le canevas',
            FilmJobs::MAKE => 'scénario validé, l\'atelier fabrique le film',
            'cancelled' => 'annulée par le créateur, d\'un clic dans le canevas',
            'failed', 'montage_failed' => 'en échec : ' . ($progress['reason'] ?? 'raison inconnue'),
            null => match ($status) {
                TrainingRequestStatus::COMPLETED->value => ($video['status'] ?? null) === MediaAssetEntity::READY ? 'vidéo prête' : 'aucune vidéo',
                TrainingRequestStatus::REJECTED->value => 'scénario refusé par le créateur',
                TrainingRequestStatus::FAILED->value => 'en échec : ' . ($reason ?? 'raison inconnue'),
                default => $status,
            },
            default => "vidéo en préparation ({$progress['phase']})",
        };
    }

    /** @param ?array<string,mixed> $progress The one of its latest video, as progress() gives it. */
    public static function isOver(TrainingRequestEntity $request, ?array $progress): bool
    {
        return in_array($request->getStatus(), [TrainingRequestStatus::COMPLETED, TrainingRequestStatus::REJECTED, TrainingRequestStatus::FAILED], true)
            && in_array($progress['phase'] ?? null, [null, 'failed', 'cancelled', 'montage_failed'], true);
    }

    /** Lightweight card summary for the thread progress bar and clickable video artifact card. */
    /** @return array<string,mixed> */
    public function summary(MediaAssetEntity $asset): array
    {
        $ready = $asset->getStatus() === MediaAssetEntity::READY;
        $output = $asset->getOutput();
        $comp = is_array($asset->getNarration()['composition'] ?? null) ? $asset->getNarration()['composition'] : [];
        $topRendition = is_array($output['renditions'][0] ?? null) ? $output['renditions'][0] : [];
        $width = (int) ($comp['width'] ?? ($topRendition['width'] ?? self::filmSize($asset)[0]));
        $height = (int) ($comp['height'] ?? ($topRendition['height'] ?? self::filmSize($asset)[1]));
        $rawImages = is_array($asset->getNarration()['preview']['images'] ?? null) ? $asset->getNarration()['preview']['images'] : [];
        $rawFrames = $rawImages['frames'] ?? [];
        $frames = is_array($rawFrames) ? array_values(array_filter($rawFrames, 'is_string')) : [];
        $hasTitlePreview = is_string($rawImages['title'] ?? null) && $rawImages['title'] !== '';
        $hasCaptionPreview = is_string($rawImages['caption'] ?? null) && $rawImages['caption'] !== '';
        $totalPreviews = $asset->is2d() && $frames !== []
            ? count($frames)
            : count($frames) + ($hasTitlePreview ? 1 : 0) + ($hasCaptionPreview ? 1 : 0);
        $posterName = $ready && is_string($output['poster'] ?? null) ? $output['poster'] : null;
        $previewName = $frames[0] ?? ($hasTitlePreview ? $rawImages['title'] : null);

        return [
            'id' => (string) $asset->getId(),
            'title' => $this->tutorialTitle($asset),
            'status' => $asset->getStatus(),
            'software_version' => $asset->getSoftwareVersion(),
            'review_status' => $asset->getReviewStatus(),
            'is_2d' => $asset->is2d(),
            'is_film' => $asset->isFilm(),
            // Made with the colours of the company.
            'on_brand' => !empty($asset->getNarration()['film']['palette']),
            'is_ingested' => $asset->isIngested(),
            // Where a film not finished is: its scenario being written, waiting for its creator, or being made.
            'film_stage' => $asset->getStatus() === MediaAssetEntity::UPLOADING ? FilmJobs::stage($asset) : null,
            'progress' => $this->progress($asset),
            'width' => $width > 0 ? $width : 1920,
            'height' => $height > 0 ? $height : 1080,
            'duration_ms' => $asset->getDurationMs(),
            'retouch' => $asset->getRetouch(),
            'failure_reason' => self::reason($asset),
            'montage' => $asset->getMontage(),
            'render' => $asset->getRender(),
            'guide_ready' => isset($asset->getPresentation()['documents']['guide_pdf']),
            'slides_ready' => isset($asset->getPresentation()['documents']['slides_pdf']),
            'poster_url' => $posterName !== null ? $this->store->getUrl($asset->prefix() . 'hls/' . $posterName, self::LINK_SECONDS) : null,
            'preview_url' => $previewName !== null ? $this->store->getUrl($asset->prefix() . 'hls/' . $previewName, self::LINK_SECONDS) : null,
            'preview_count' => $totalPreviews,
            'preview_breakdown' => [
                'effects_frames' => count($frames),
                'title_screen' => $hasTitlePreview,
                'subtitles' => $hasCaptionPreview,
            ],
        ];
    }

    /** @return array<string,mixed> */
    public function view(MediaAssetEntity $asset, string $base): array
    {
        $ready = $asset->getStatus() === MediaAssetEntity::READY;
        $output = $asset->getOutput();
        $image = fn(mixed $name): ?string => $ready && is_string($name) ? $this->store->getUrl($asset->prefix() . 'hls/' . $name, self::LINK_SECONDS) : null;
        $previewImage = fn(mixed $name): ?string => is_string($name) ? $this->store->getUrl($asset->prefix() . 'hls/' . $name, self::LINK_SECONDS) : null;
        $rawFrames = $asset->getNarration()['preview']['images']['frames'] ?? [];
        $frames = array_values(array_filter(array_map($previewImage, is_array($rawFrames) ? $rawFrames : [])));

        $comp = is_array($asset->getNarration()['composition'] ?? null) ? $asset->getNarration()['composition'] : [];
        $topRendition = is_array($output['renditions'][0] ?? null) ? $output['renditions'][0] : [];
        $width = (int) ($comp['width'] ?? ($topRendition['width'] ?? self::filmSize($asset)[0]));
        $height = (int) ($comp['height'] ?? ($topRendition['height'] ?? self::filmSize($asset)[1]));
        $fps = (int) ($comp['fps'] ?? ($asset->getNarration()['render_qa']['video']['fps'] ?? 0));
        $rawMusic = is_array($asset->getNarration()['music'] ?? null) ? $asset->getNarration()['music'] : null;
        $music = $rawMusic === null ? null : [
            'bpm' => isset($rawMusic['bpm']) ? round((float) $rawMusic['bpm'], 1) : null,
            'drop_s' => isset($rawMusic['drop_s']) ? round((float) $rawMusic['drop_s'], 2) : null,
            'target_drop_s' => isset($rawMusic['target_drop_s']) ? round((float) $rawMusic['target_drop_s'], 2) : null,
            'duration_s' => isset($rawMusic['duration_s']) ? round((float) $rawMusic['duration_s'], 2) : null,
        ];

        return [
            'id' => (string) $asset->getId(),
            'title' => $this->tutorialTitle($asset),
            'status' => $asset->getStatus(),
            'software_version' => $asset->getSoftwareVersion(),
            'review_status' => $asset->getReviewStatus(),
            'is_2d' => $asset->is2d(),
            'is_film' => $asset->isFilm(),
            // Made with the colours of the company.
            'on_brand' => !empty($asset->getNarration()['film']['palette']),
            'is_ingested' => $asset->isIngested(),
            'audio_mode' => Narrations::audioMode($asset),
            'montage_version' => (int) ($output['montage'] ?? 0),
            'film' => $this->film($asset),
            'progress' => $this->progress($asset),
            // The style this film was the demo of, once made: its creator keeps it, or not.
            'film_style' => $this->madeStyle($asset),
            'width' => $width > 0 ? $width : 1920,
            'height' => $height > 0 ? $height : 1080,
            'fps' => $fps > 0 ? $fps : null,
            'duration_ms' => $asset->getDurationMs(),
            'music' => $music,
            'failure_reason' => self::reason($asset),
            'poster_url' => $image($output['poster'] ?? null),
            'master_url' => $ready ? "{$base}/hls/master" : null,
            'download_url' => $ready && is_string($output['mp4'] ?? null) ? "{$base}/download" : null,
            'render_qa' => is_array($asset->getNarration()['render_qa'] ?? null) ? $asset->getNarration()['render_qa'] : null,
            // Burned into the image by the montage, they are not drawn a second time by the player (23/11).
            'subtitles_url' => $ready && ($output['burned'] ?? false) !== true && (!self::usesSourceAudio($asset) || $this->spoken($asset) !== []) ? "{$base}/subtitles" : null,
            'captions' => Captions::of($asset) + ['size_px' => Captions::SIZES[Captions::of($asset)['size']]],
            // The preview of a retouch or 2D lesson, before its montage/render.
            'retouch' => [
                'status' => $asset->getRetouch(),
                'title_url' => $previewImage($asset->getNarration()['preview']['images']['title'] ?? null),
                'caption_url' => $previewImage($asset->getNarration()['preview']['images']['caption'] ?? null),
                'frames' => $frames,
                'montage' => $asset->getMontage(),
            ],
            'chapters' => array_map(fn(array $c): array => $c + [
                'thumbnail_url' => $image($output['thumbnails'][(string) $c['step']] ?? null),
                'image_url' => $image($output['guide'][(string) $c['step']] ?? null),
            ], $this->chapters($asset)),
            // The written guide (lot 5, D): what is said around the steps, and its PDF.
            'guide' => [
                'title' => $this->tutorialTitle($asset),
                'introduction' => Narrations::said($asset, 'introduction', (string) ($this->scenario($asset)['introduction'] ?? '')),
                'conclusion' => Narrations::said($asset, 'conclusion', (string) ($this->scenario($asset)['conclusion'] ?? '')),
                'logo_url' => CompanyLogos::url($asset->getWorkspace()),
                'pdf_url' => $ready ? "{$base}/guide" : null,
            ],
            // The staged guide (retours du 10/11): the layout of each step, where its rendering is, what it exports.
            'presentation' => [
                'layouts' => GuideLayouts::choose(
                    array_values(array_filter($this->scenario($asset)['etapes'] ?? [], 'is_array')),
                    $asset->getSteps() ?? [],
                    $asset->getPresentation()['chosen'] ?? [],
                ),
                'chosen' => (object) ($asset->getPresentation()['chosen'] ?? []),
                'render' => $asset->getRender(),
                'version' => $asset->getPresentation()['version'] ?? null,
                'exports' => [
                    'guide' => $ready ? "{$base}/guide" : null,
                    'slides' => isset($asset->getPresentation()['documents']['slides_pdf']) ? "{$base}/slides" : null,
                    'steps' => ($asset->getPresentation()['documents']['steps_png'] ?? []) !== [] ? "{$base}/steps" : null,
                    'clips' => ($asset->getPresentation()['documents']['clips_mp4'] ?? []) !== [] ? "{$base}/clips" : null,
                ],
                'preview' => "{$base}/preview",
            ],
        ];
    }

    /** Why it failed, without the name of a supplier. */
    private static function reason(MediaAssetEntity $asset): ?string
    {
        return $asset->getFailureReason() === null ? null : ProviderNames::hide($asset->getFailureReason());
    }

    /** @return array{slug:string,name:string,kept:bool}|null */
    private function madeStyle(MediaAssetEntity $asset): ?array
    {
        $slug = $asset->getNarration()['film']['made_style'] ?? null;
        $style = is_string($slug) ? ($asset->getWorkspace()->getFilmStyles()[$slug] ?? null) : null;

        return is_array($style) && ($style['deleted'] ?? false) !== true && $asset->getStatus() === MediaAssetEntity::READY
            ? ['slug' => $slug, 'name' => (string) ($style['name'] ?? $slug), 'kept' => ($style['kept'] ?? false) === true]
            : null;
    }

    /**
     * The size a film was asked in (`1080×1920`), before it has renditions to say it; 1920×1080 otherwise.
     *
     * @return array{0:int,1:int}
     */
    private static function filmSize(MediaAssetEntity $asset): array
    {
        $format = $asset->getNarration()['film']['format'] ?? null;

        return is_string($format) && preg_match('/\A(\d{3,4})×(\d{3,4})\z/u', $format, $m) === 1 ? [(int) $m[1], (int) $m[2]] : [1920, 1080];
    }

    /**
     * Where the work on this video is, the same for the thread and the canvas: only what is known. Null when nothing
     * is under way. `since` is when it was asked, `now` the clock of the server, for the time that passes.
     *
     * @return array<string,mixed>|null
     */
    private function progress(MediaAssetEntity $asset): ?array
    {
        $status = $asset->getStatus();
        $studio2d = $asset->is2d() && !$asset->isFilm();
        $film = $this->film($asset);
        $phase = match (true) {
            $status === MediaAssetEntity::FAILED => $asset->getFailureReason() === FilmJobs::CANCELLED ? 'cancelled' : 'failed',
            $film !== null => 'film',
            $status === MediaAssetEntity::UPLOADING => $studio2d ? null : 'sending',
            $status === MediaAssetEntity::PROCESSING => $studio2d ? 'render' : 'preparing',
            $asset->getMontage() === MediaAssetEntity::MONTAGE_PENDING => $studio2d ? 'render' : 'montage',
            $asset->getMontage() === MediaAssetEntity::MONTAGE_FAILED => 'montage_failed',
            $asset->getRender() === MediaAssetEntity::RENDER_PENDING && $asset->isIngested() => 'documents',
            default => null,
        };
        if ($phase === null) {
            return null;
        }

        return [
            'phase' => $phase,
            'waiting' => $film !== null ? $film['stage'] !== FilmJobs::REVIEW && !$film['working'] : $phase !== 'sending' && $asset->getAttempts() === 0,
            'since' => $film !== null ? $film['started_at'] : $asset->getWorkingSince()?->getTimestamp(),
            'now' => time(),
            'reason' => in_array($phase, ['failed', 'montage_failed'], true) ? self::reason($asset) : null,
            'is_film' => $asset->isFilm(),
            'film' => $film === null ? null : [
                'stage' => $film['stage'],
                'ahead' => $film['ahead'],
                'new_style' => $film['new_style'],
                'reached' => $asset->getNarration()['film']['reached'] ?? null,
                'step' => $film['progress']['step'] ?? null,
                'draft_at' => $film['draft']['at'] ?? null,
                'detail' => $film['progress']['detail'] ?? '',
                // What the film looks like so far: its latest drawings, or the pictures of its scenario.
                'pictures' => array_map(
                    fn(string $name): string => $this->store->getUrl($asset->prefix() . 'hls/' . $name, self::LINK_SECONDS),
                    array_values(array_filter($asset->getNarration()['film']['drawings'] ?? [], 'is_string')),
                ) ?: ($film['plan']['images'] ?? []),
            ],
        ];
    }

    /**
     * A film of the studio not finished yet, for its creator: its stage, its place in the queue, what the studio
     * says it is doing, and its scenario once written.
     *
     * @return array<string,mixed>|null
     */
    private function film(MediaAssetEntity $asset): ?array
    {
        $stage = FilmJobs::stage($asset);
        if ($stage === null || $asset->getStatus() !== MediaAssetEntity::UPLOADING) {
            return null;
        }
        $film = $asset->getNarration()['film'];
        $working = $stage !== FilmJobs::REVIEW && $asset->getAttempts() > 0;
        // Those the studio takes before this one: the film it holds, the scenarios, then the films asked earlier.
        $ahead = $stage === FilmJobs::REVIEW || $working ? 0 : (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM media_asset WHERE ' . FilmJobs::WAITING . ' AND id <> ? AND (attempts > 0 OR updated_at < ?'
            . ($stage === FilmJobs::MAKE ? " OR JSON_UNQUOTE(JSON_EXTRACT(narration, '$.film.stage')) = 'plan'" : '') . ')',
            [MediaAssetEntity::UPLOADING, $asset->getId()->getValue()->getBytes(), $asset->getUpdatedAt()->format('Y-m-d H:i:s')],
        );
        $plan = is_array($film['plan'] ?? null) ? $film['plan'] : null;
        $draft = $stage === FilmJobs::PLAN && is_string($film['draft']['text'] ?? null) ? $film['draft'] : null;

        return [
            'stage' => $stage,
            'quality' => is_string($film['quality'] ?? null) ? $film['quality'] : null,
            // A style of its own the company is making: the scenario shows the style, the film is its demo.
            'new_style' => is_string($film['new_style'] ?? null) ? $film['new_style'] : null,
            'working' => $working,
            'ahead' => $ahead,
            'started_at' => $working && is_int($film['started_at'] ?? null) ? $film['started_at'] : null,
            'progress' => $working && is_array($film['progress'] ?? null) ? $film['progress'] : null,
            'steps' => FilmJobs::STEPS,
            // The words of the scenario being written, its pictures still to come.
            'draft' => $draft === null ? null : ['text' => $draft['text'], 'at' => (int) ($draft['at'] ?? 0)],
            'plan' => $plan === null ? null : [
                'version' => (int) ($plan['version'] ?? 1),
                'text' => (string) ($plan['text'] ?? ''),
                'images' => array_map(
                    fn(string $name): string => $this->store->getUrl($asset->prefix() . 'hls/' . $name, self::LINK_SECONDS),
                    array_values(array_filter(is_array($plan['images'] ?? null) ? $plan['images'] : [], 'is_string')),
                ),
            ],
        ];
    }

    /**
     * The title of the tutorial: the one of the request, given by the creator
     * or made by Claude from what was asked; without one, the title of its
     * conversation, or the first line of what was asked. The conversation
     * comes after (essai du 23/11): it is titled by its first message, which
     * can be a greeting.
     */
    public function tutorialTitle(MediaAssetEntity $asset): string
    {
        $request = $asset->getTrainingRequest();
        $title = trim((string) $request->getTitle()) ?: $this->conversationTitle($request);

        return self::formatTutorialTitle($title, $request->getPrompt());
    }

    public static function formatTutorialTitle(string $title, string $prompt): string
    {
        if ($title === '') {
            $title = trim(strtok($prompt, "\n") ?: '');
        }

        return mb_strlen($title) > 120 ? rtrim(mb_substr($title, 0, 119)) . '…' : $title;
    }

    /**
     * The guide as a PDF: rendered through the unified DemoBox Chromium Studio PDF Engine
     * (`resources/guide/guide.php`, Source Serif 4 + Inter, Brand Kit accent, inline captures),
     * falling back cleanly to pure-PHP `GuidePdf` if Chromium is unreachable.
     */
    public function guidePdf(MediaAssetEntity $asset, ?string $logo): string
    {
        $workspace = $asset->getWorkspace();
        $scenario = $this->scenario($asset);
        $captured = $asset->getSteps() ?? [];
        $output = $asset->getOutput();
        $layouts = GuideLayouts::choose(
            array_values(array_filter($scenario['etapes'] ?? [], 'is_array')),
            $captured,
            $asset->getPresentation()['chosen'] ?? [],
        );

        $toDataUri = function (?string $name) use ($asset): ?array {
            if (!is_string($name) || preg_match(MediaJobs::FILE_NAME, $name) !== 1) {
                return null;
            }
            $bytes = $this->store->read($asset->prefix() . 'hls/' . $name);
            if ($bytes === '') {
                return null;
            }
            $mime = str_starts_with($bytes, "\x89PNG") ? 'image/png' : 'image/jpeg';

            return ['bytes' => $bytes, 'uri' => 'data:' . $mime . ';base64,' . base64_encode($bytes)];
        };

        $docSteps = [];
        $fallbackSteps = [];
        foreach ($this->chapters($asset) as $c) {
            $key = (string) $c['step'];
            $c2 = $captured[$key] ?? [];
            $cleanTitle = PdfText::cleanPlain((string) preg_replace('/^Étape \d+ · /u', '', $c['title']));
            $cleanComment = PdfText::cleanPlain((string) $c['comment']);

            $beforeFile = $toDataUri(is_string($c2['before'] ?? null) ? $c2['before'] : null);
            $afterFile = $toDataUri(is_string($c2['after'] ?? null) ? $c2['after'] : null);
            $guideFile = $toDataUri(is_string($output['guide'][$key] ?? null) ? $output['guide'][$key] : null);
            $mainFile = $beforeFile ?? $guideFile;

            $docSteps[$c['step']] = [
                'number' => $c['step'],
                'title' => PdfText::frenchTypography($cleanTitle),
                'comment' => $cleanComment,
                'image' => $mainFile['uri'] ?? null,
                'before' => $beforeFile['uri'] ?? null,
                'after' => $afterFile['uri'] ?? null,
                'point' => $c2['point'] ?? null,
                'layout' => $layouts[$key] ?? ['kind' => 'full'],
            ];

            $fallbackSteps[] = [
                'title' => $cleanTitle,
                'comment' => $cleanComment,
                'image' => ($guideFile ?? $beforeFile)['bytes'] ?? null,
            ];
        }

        $logoColors = $this->logos->colors($workspace);
        $theme = GuideTheme::css(GuideTheme::of($workspace), $logoColors);
        $theme['accent'] = StudioPdfRenderer::resolveBrandAccent($workspace, $logoColors);

        $doc = [
            'title' => PdfText::frenchTypography(PdfText::cleanPlain($this->tutorialTitle($asset))),
            'company' => PdfText::cleanPlain($workspace->getName()->value) ?: 'DemoBox',
            'date' => (new DateTimeImmutable())->format('d/m/Y'),
            'logo' => $this->studioPdf->logoDataUri($workspace),
            'introduction' => PdfText::cleanPlain(Narrations::said($asset, 'introduction', (string) ($scenario['introduction'] ?? ''))),
            'conclusion' => PdfText::cleanPlain(Narrations::said($asset, 'conclusion', (string) ($scenario['conclusion'] ?? ''))),
            'theme' => $theme,
            'steps' => $docSteps,
            'reminder' => GuidePages::reminder($asset, $scenario),
        ];

        return $this->studioPdf->renderGuide($doc, $fallbackSteps, $logo);
    }

    /** The title of the conversation of a request, or '' when it has none. */
    public function conversationTitle(TrainingRequestEntity $request): string
    {
        $thread = $this->em->getRepository(ConversationEntity::class)->findOneBy(['trainingRequest' => $request]);

        return $thread instanceof ConversationEntity ? trim($thread->getTitle()) : '';
    }

    /** @return array<string,mixed> */
    private function scenario(MediaAssetEntity $asset): array
    {
        return $asset->getScenario()?->getScenario() ?? [];
    }

    /**
     * The chapters with what the tutorial says: the gesture of the step in
     * plain words, and its comment as text.
     *
     * @return list<array{step:int,start_ms:int,end_ms:int,title:string,comment:string}>
     */
    public function chapters(MediaAssetEntity $asset): array
    {
        if ($asset->is2d()) {
            $scenes = [];
            foreach ($asset->getNarration()['composition']['scenes'] ?? [] as $s) {
                if (is_array($s) && isset($s['step'])) {
                    $scenes[(int) $s['step']] = $s;
                }
            }

            return array_map(static function (array $c) use ($scenes, $asset): array {
                $scene = $scenes[$c['step']] ?? [];
                $title = is_string($scene['title'] ?? null) && trim($scene['title']) !== ''
                    ? trim($scene['title'])
                    : ($asset->isFilm() ? 'Le film' : "Scène {$c['step']}");

                return $c + ['title' => $title, 'comment' => Narrations::said($asset, "step:{$c['step']}", (string) ($scene['voice_text'] ?? ''))];
            }, $asset->getChapters());
        }
        $steps = $asset->getScenario()?->getScenario()['etapes'] ?? [];

        return array_map(static function (array $c) use ($steps, $asset): array {
            $step = is_array($steps[$c['step'] - 1] ?? null) ? $steps[$c['step'] - 1] : [];

            // The comment is what the voice says, corrected or not (lot 5, E).
            return $c + ['title' => self::title($c['step'], $step), 'comment' => Narrations::said($asset, "step:{$c['step']}", (string) ($step['commentaire'] ?? ''))];
        }, $asset->getChapters());
    }

    public function master(MediaAssetEntity $asset): string
    {
        $lines = ['#EXTM3U', '#EXT-X-VERSION:3'];
        foreach ($asset->getOutput()['renditions'] ?? [] as $r) {
            $resolution = $r['width'] > 0 ? ",RESOLUTION={$r['width']}x{$r['height']}" : '';
            $lines[] = '#EXT-X-STREAM-INF:BANDWIDTH=' . max(1, (int) $r['bandwidth']) . $resolution;
            $lines[] = basename((string) $r['playlist'], '.m3u8');
        }

        return implode("\n", $lines) . "\n";
    }

    /** A rendition's playlist, its segments signed, its key served by the platform. Null for an unknown one. */
    public function rendition(MediaAssetEntity $asset, string $name, string $keyUrl): ?string
    {
        $known = array_column($asset->getOutput()['renditions'] ?? [], 'playlist');
        if (!in_array("{$name}.m3u8", $known, true)) {
            return null;
        }
        $lines = [];
        foreach (preg_split('/\R/', $this->store->read($asset->prefix() . "hls/{$name}.m3u8")) ?: [] as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#EXT-X-KEY')) {
                $line = (string) preg_replace('/URI="[^"]*"/', 'URI="' . $keyUrl . '"', $line);
            } elseif ($line !== '' && !str_starts_with($line, '#')) {
                // Only the segments of this video, by name: nothing in a playlist points elsewhere.
                if (preg_match(MediaJobs::FILE_NAME, $line) !== 1) {
                    continue;
                }
                $line = $this->store->getUrl($asset->prefix() . 'hls/' . $line, self::LINK_SECONDS);
            }
            $lines[] = $line;
        }

        return implode("\n", $lines) . "\n";
    }

    /** The 16 bytes that open the segments. */
    public function key(MediaAssetEntity $asset): string
    {
        return $this->encrypter->decrypt((string) $asset->getHlsKey(), MediaJobs::keyContext($asset));
    }

    private static function usesSourceAudio(MediaAssetEntity $asset): bool
    {
        return $asset->isIngested() && isset($asset->getNarration()['video_vision'])
            && Narrations::audioMode($asset) === Narrations::AUDIO_KEEP_ORIGINAL;
    }

    /** WebVTT timed to studio speech, the original source or the placed narration tracks. */
    public function subtitles(MediaAssetEntity $asset): string
    {
        $spans = $this->spoken($asset);
        // A film of the studio has one chapter and no step to read: its subtitles are its own, or none.
        if ($spans === [] && !$asset->isFilm() && !self::usesSourceAudio($asset)) {
            foreach ($this->chapters($asset) as $c) {
                $spans[] = [$c['start_ms'], $c['end_ms'], $c['comment'] !== '' ? $c['comment'] : $c['title']];
            }
        }
        $cues = ['WEBVTT', ''];
        $number = 0;
        foreach ($spans as [$start, $end, $text]) {
            if ($end <= $start) {
                continue;
            }
            // A cue never holds "-->" nor an empty line: it would end early or break the file.
            $text = trim((string) preg_replace("/\n{2,}/", "\n", str_replace('-->', '→', $text)));
            $cues[] = (string) ++$number;
            $cues[] = self::time($start) . ' --> ' . self::time($end);
            $cues[] = $text;
            $cues[] = '';
        }

        return implode("\n", $cues);
    }

    /**
     * The sentences of the voice-over, timed: each placed track is cut into
     * sentences, and each sentence lasts its share of the track by length.
     *
     * @return list<array{0:int,1:int,2:string}>
     */
    private function spoken(MediaAssetEntity $asset): array
    {
        $narration = $asset->getNarration() ?? [];
        if (self::usesSourceAudio($asset)) {
            $vision = $narration['video_vision'];
            $duration = (int) $asset->getDurationMs();
            // Timings belong to the source. Never substitute suggested narration or reuse after cuts.
            if (abs($duration - (int) ($vision['source_duration_ms'] ?? 0)) > 100) {
                return [];
            }
            $spans = [];
            $last = 0;
            foreach ($vision['source_captions'] ?? [] as $cue) {
                $start = max($last, (int) ($cue['start_ms'] ?? 0));
                $end = min($duration, (int) ($cue['end_ms'] ?? 0));
                $text = trim(strip_tags((string) ($cue['text'] ?? '')));
                if ($end > $start && $text !== '') {
                    $spans[] = [$start, $end, $text];
                    $last = $end;
                }
            }

            return $spans;
        }
        if ($asset->isFilm()) {
            return is_array($narration['film']['cues'] ?? null) ? $narration['film']['cues'] : [];
        }
        $texts = [];
        foreach ($narration['tracks'] ?? [] as $t) {
            $texts[$t['part'] . ':' . ($t['step'] ?? '')] = (string) $t['text'];
        }
        $spans = [];
        foreach ($narration['placements'] ?? [] as $p) {
            $text = $texts[$p['part'] . ':' . ($p['step'] ?? '')] ?? '';
            $sentences = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?…])\s+/u', $text) ?: [])));
            $total = array_sum(array_map('mb_strlen', $sentences));
            $at = (int) $p['start_ms'];
            foreach ($sentences as $sentence) {
                $length = (int) round($p['duration_ms'] * mb_strlen($sentence) / max(1, $total));
                $spans[] = [$at, $at + $length, $sentence];
                $at += $length;
            }
        }

        return $spans;
    }

    /** The gesture of a step in the words of the canvas: « Clic sur « Nouvelle facture » » or natural step title for ingested videos. */
    public static function title(int $number, array $step): string
    {
        $explicitTitle = is_string($step['titre'] ?? null) ? trim($step['titre']) : '';
        if ($explicitTitle !== '' || ($step['action'] ?? '') === 'gesture') {
            $label = $explicitTitle !== '' ? $explicitTitle : trim((string) ($step['cible'] ?? ''));

            return $label !== '' ? "Étape {$number} · {$label}" : "Étape {$number}";
        }
        $target = trim((string) ($step['cible'] ?? ''));
        $value = (string) ($step['valeur'] ?? '');
        $named = self::named($target);
        $said = match ($step['action'] ?? '') {
            'type' => $target === '' ? 'Saisir « ' . trim($value) . ' »' : 'Saisir « ' . trim($value) . " » dans {$named}",
            'key' => $target === '' || $target === 'Clavier' ? "Touche « {$value} »" : "Touche « {$value} » sur {$named}",
            'left_click_drag' => "Glisser de {$named} vers " . self::named($value),
            default => (self::CLICKS[$step['action'] ?? ''] ?? self::CLICKS['left_click']) . " {$named}",
        };

        return "Étape {$number} · {$said}";
    }

    /**
     * A target in a title. The agent often describes it with its label in quotes and where it is (« Champ de recherche
     * « Rechercher » en haut de la page »): the title keeps the element and its label, never quotes in quotes.
     */
    private static function named(string $target): string
    {
        if (preg_match('/\A([^«»]*«[^«»]*»)/u', $target, $m) !== 1) {
            return "« {$target} »";
        }
        $named = trim($m[1]);
        // A word, not a name: lower case (« champ »), unless it is an acronym (« URL »).
        $second = mb_substr($named, 1, 1);

        return $second !== '' && mb_strtolower($second) === $second ? mb_strtolower(mb_substr($named, 0, 1)) . mb_substr($named, 1) : $named;
    }

    /** Markdown as plain text: what a subtitle can show. */
    public static function plain(string $markdown): string
    {
        $text = (string) preg_replace('/!\[[^\]]*\]\([^)]*\)/', '', $markdown);
        $text = (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $text);
        $text = (string) preg_replace('/^\s{0,3}(#{1,6}\s+|>\s?|[-*+]\s+(\[[ xX]\]\s+)?|\d+\.\s+)/m', '', $text);
        $text = (string) preg_replace('/(\*\*|__|\*|_|~~|`)(.+?)\1/', '$2', $text);
        $text = str_replace(['`', '<', '>'], ['', '‹', '›'], $text);

        return trim((string) preg_replace("/[ \t]+/", ' ', $text));
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d.%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1000) % 60, $ms % 1000);
    }
}
