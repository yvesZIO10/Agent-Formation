<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\TutorialReplayEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\SimulationBuilder;
use Shared\Domain\PiiRedactor;
use User\Domain\Entities\UserEntity;

/**
 * The video of a recording, on its way from the workstation to the bucket:
 * a multipart upload the workstation feeds through signed links, and resumes
 * after a cut by asking which parts the storage already holds. The quota of
 * the plan is taken when the upload starts and given back if it fails.
 */
class MediaAssets
{
    /** The parts the workstation sends, and the most it may send. */
    public const PART_BYTES = 16 * 1024 * 1024;
    public const MAX_BYTES = 4 * 1024 * 1024 * 1024;
    public const MAX_DURATION_MS = 4 * 3600 * 1000;
    /** A part link lives an hour: a slow line sends 16 MB in less. */
    public const PART_URL_SECONDS = 3600;

    public function __construct(
        private EntityManagerInterface $em,
        private MediaStore $store,
        private QuotaService $quotas,
        private ?SimulationBuilder $simulationBuilder = null,
    ) {
    }

    public function isAvailable(): bool
    {
        return $this->store->isConfigured();
    }

    public function ofRun(AgentRunEntity $run): ?MediaAssetEntity
    {
        return $this->em->getRepository(MediaAssetEntity::class)->findOneBy(['run' => $run]);
    }

    /**
     * Starts the upload of a recording's video, or gives back the one already
     * started with the same file: a workstation that restarts resumes, it does
     * not start over.
     *
     * @param mixed $chapters untrusted
     * @throws InvalidArgumentException a file or chapters the platform refuses
     * @throws MediaConflict another file for this run, or the quota of the plan
     */
    public function start(AgentRunEntity $run, int $size, string $sha256, int $durationMs, mixed $chapters, mixed $captures = null): MediaAssetEntity
    {
        $retouch = $run->getKind() === AgentRunKind::RETOUCH;
        $replayChapters = $run->getKind() === AgentRunKind::REPLAY_CHAPTERS;
        if (!in_array($run->getKind(), [AgentRunKind::RECORDING, AgentRunKind::RETOUCH, AgentRunKind::REPLAY_CHAPTERS], true) || !in_array($run->getStatus(), [AgentRunStatus::RUNNING, AgentRunStatus::SUCCEEDED], true)) {
            throw new MediaConflict(MediaConflict::NOT_A_RECORDING);
        }
        $sha256 = strtolower($sha256);
        if ($size < 1 || $size > self::MAX_BYTES) {
            throw new InvalidArgumentException('Une vidéo fait entre 1 octet et 4 Go.');
        }
        if (!preg_match('/^[0-9a-f]{64}$/', $sha256)) {
            throw new InvalidArgumentException("L'empreinte SHA-256 de la vidéo est attendue en hexadécimal.");
        }
        if ($durationMs < 1 || $durationMs > self::MAX_DURATION_MS) {
            throw new InvalidArgumentException('Une vidéo dure entre une milliseconde et quatre heures.');
        }
        $raw = $chapters;
        $scenarioSteps = $run->getTrainingRequest()->getCurrentScenario()?->getScenario()['etapes'] ?? [];
        $scenarioSteps = is_array($scenarioSteps) ? $scenarioSteps : [];
        $chapters = self::chapters($chapters, $durationMs, count($scenarioSteps), partial: $replayChapters);
        $captured = self::captured($raw, $captures, $scenarioSteps);
        if ($run->getTrainingRequest()->getWorkspace()->isAutoPiiBlur()) {
            $captured = self::redactCapturedPii($captured);
        }

        $activeReplay = null;
        if ($replayChapters) {
            $activeReplay = $this->em->getRepository(TutorialReplayEntity::class)->findOneBy(
                ['trainingRequest' => $run->getTrainingRequest(), 'status' => TutorialReplayEntity::ACTIVE_STATUSES],
                ['createdAt' => 'DESC', 'id.value' => 'DESC'],
            );
            if (!$activeReplay instanceof TutorialReplayEntity) {
                throw new MediaConflict(MediaConflict::NOT_A_RECORDING);
            }
            if ($chapters === []) {
                throw new InvalidArgumentException('Un ré-enregistrement partiel doit inclure au moins un chapitre.');
            }
        }

        $asset = $this->ofRun($run);
        if ($asset !== null) {
            if ($asset->getSize() !== $size || $asset->getSha256() !== $sha256) {
                throw new MediaConflict(MediaConflict::ANOTHER_FILE);
            }

            return $asset;
        }

        $workspace = $run->getTrainingRequest()->getWorkspace();
        // The storage of the company; what the video cost (Claude, the voice) is paid in credits as it is made.
        if (!$this->quotas->consume($workspace, Quota::STORAGE_BYTES, $size)) {
            throw new MediaConflict(MediaConflict::QUOTA);
        }

        $asset = new MediaAssetEntity($run, $size, $sha256, $durationMs, $chapters);
        if ($captured !== []) {
            $asset->captured($captured);
        }
        // The video retouched keeps what was said and chosen on the former one: its voice-over and its retouches,
        // the captures of its steps, the layouts of its guide. Its chapters are the filmed ones, sent again.
        $former = $retouch ? $this->latestReady($run->getTrainingRequest()) : ($activeReplay?->getBaseAsset());
        if ($former !== null) {
            $carried = array_diff_key($former->getNarration() ?? [], ['filmed' => true, 'placements' => true, 'preview' => true, 'openscreen' => true, 'splice' => true]);
            if ($activeReplay !== null) {
                $carried['splice'] = [
                    'replay_id' => (string) $activeReplay->getId(),
                    'base_asset_id' => (string) $former->getId(),
                    'target_steps' => array_values(array_map(static fn(array $c): int => $c['step'], $chapters)),
                    'recorded_chapters' => $chapters,
                ];
            }
            $asset->narrate($carried);
            if ($replayChapters && $former->getSteps() !== null) {
                $asset->captured($captured + $former->getSteps());
            } elseif ($captured === [] && $former->getSteps() !== null) {
                $asset->captured($former->getSteps());
            }
            $asset->choose($former->getPresentation()['chosen'] ?? []);
        }
        if ($activeReplay !== null) {
            $asset->markPendingValidation();
            $asset->tagSoftwareVersion($activeReplay->getTargetVersion());
            $activeReplay->attachCandidate($asset);
        }
        $asset->startUpload($this->store->createUpload($asset->sourceKey()));
        $this->em->persist($asset);
        $this->em->flush();

        return $asset;
    }

    /** The latest active (published, non-candidate) ready video of a request. */
    public function latestReady(TrainingRequestEntity $request): ?MediaAssetEntity
    {
        $asset = $this->em->getRepository(MediaAssetEntity::class)->findOneBy(
            ['trainingRequest' => $request, 'status' => MediaAssetEntity::READY, 'reviewStatus' => null],
            ['createdAt' => 'DESC', 'id.value' => 'DESC'],
        );

        return $asset instanceof MediaAssetEntity ? $asset : null;
    }

    /** The workstation that filmed the latest ready video of a request: its OpenScreen project is there (23/11). */
    public function filmedOn(TrainingRequestEntity $request): ?string
    {
        $asset = $this->latestReady($request);

        return $asset === null ? null : (string) $asset->getRun()->getWorkstation()->getId();
    }

    /**
     * What a retouch run does (23/11): the operations asked in the thread, and the filmed chapters and length, which
     * these operations keep: the workstation sends them back with the video retouched.
     *
     * @return array{ops:list<array<string,mixed>>,chapters:list<array<string,int>>,duration_ms:int}
     */
    public function retouchOf(TrainingRequestEntity $request): array
    {
        $asset = $this->latestReady($request);
        $chapters = $asset === null ? [] : ($asset->getNarration()['filmed'] ?? $asset->getChapters());

        return [
            'ops' => $asset === null ? [] : array_values($asset->getNarration()['openscreen']['ops'] ?? []),
            'chapters' => $chapters,
            'duration_ms' => $chapters === [] ? 0 : max(array_column($chapters, 'end_ms')),
        ];
    }

    /**
     * Where the upload stands: the parts the storage holds, and a fresh link
     * for every other one.
     *
     * @return array{asset_id:string,status:string,part_size:int,received:list<int>,parts:list<array{n:int,url:string}>}
     */
    public function progress(MediaAssetEntity $asset): array
    {
        $received = [];
        $parts = [];
        if ($asset->getStatus() === MediaAssetEntity::UPLOADING && $asset->getUploadId() !== null) {
            $held = $this->store->parts($asset->sourceKey(), $asset->getUploadId());
            for ($n = 1; $n <= $this->partCount($asset); $n++) {
                if (isset($held[$n]) && $held[$n]['size'] === $this->partSize($asset, $n)) {
                    $received[] = $n;
                    continue;
                }
                $parts[] = ['n' => $n, 'url' => $this->store->partUrl($asset->sourceKey(), $asset->getUploadId(), $n, self::PART_URL_SECONDS)];
            }
        }

        return [
            'asset_id' => (string) $asset->getId(),
            'status' => $asset->getStatus(),
            'part_size' => self::PART_BYTES,
            'received' => $received,
            'parts' => $parts,
            'captures' => $this->awaitedCaptures($asset),
        ];
    }

    /**
     * The captures of the guide (retours du 10/11) not yet in the storage, with a link to write each one. A missing
     * one never holds the video back: the guide does without it.
     *
     * @return list<array{name:string,url:string}>
     */
    private function awaitedCaptures(MediaAssetEntity $asset): array
    {
        if ($asset->getStatus() !== MediaAssetEntity::UPLOADING) {
            return [];
        }
        $awaited = [];
        foreach ($asset->getSteps() ?? [] as $stepKey => $step) {
            if ($stepKey === '_telemetry' && is_string($step['file'] ?? null)) {
                $name = $step['file'];
                if ($this->store->size($asset->prefix() . 'hls/' . $name) === null) {
                    $awaited[] = ['name' => $name, 'url' => $this->store->putUrl($asset->prefix() . 'hls/' . $name, self::PART_URL_SECONDS, public: true)];
                }
                continue;
            }
            foreach (['before', 'after'] as $side) {
                $name = $step[$side] ?? null;
                if (is_string($name) && $this->store->size($asset->prefix() . 'hls/' . $name) === null) {
                    $awaited[] = ['name' => $name, 'url' => $this->store->putUrl($asset->prefix() . 'hls/' . $name, self::PART_URL_SECONDS, public: true)];
                }
            }
        }

        return $awaited;
    }

    /**
     * What the workstation captured at each step (retours du 10/11): the screen before and after (only names it
     * announced), the point clicked in the screen before (fractions), how much the screen changed.
     *
     * @param mixed $chapters untrusted
     * @param mixed $captures untrusted, the names announced
     * @param array<mixed> $scenarioSteps optional scenario steps used to redact sensitive `expected_input` before DB storage
     * @return array<string,array<string,mixed>>
     */
    public static function captured(mixed $chapters, mixed $captures, array $scenarioSteps = []): array
    {
        $names = is_array($captures) && array_is_list($captures) && count($captures) <= 400 ? $captures : [];
        foreach ($names as $name) {
            if (!is_string($name) || preg_match(MediaJobs::FILE_NAME, $name) !== 1 || $name === 'source.mp4') {
                throw new InvalidArgumentException('Une capture est nommée en minuscules, chiffres, points, tirets et soulignés.');
            }
        }
        $kept = [];
        foreach (is_array($chapters) ? $chapters : [] as $c) {
            if (!is_array($c) || !is_int($c['step'] ?? null)) {
                continue;
            }
            $step = [];
            $point = $c['point'] ?? null;
            if (is_array($point) && count($point) === 2 && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) {
                [$x, $y] = [(float) $point[0], (float) $point[1]];
                if ($x >= 0 && $x <= 1 && $y >= 0 && $y <= 1) {
                    $step['point'] = [$x, $y];
                }
            }
            if (is_numeric($c['ecart'] ?? null) && (float) $c['ecart'] >= 0 && (float) $c['ecart'] <= 1) {
                $step['change'] = (float) $c['ecart'];
            }
            foreach (['avant' => 'before', 'apres' => 'after'] as $from => $to) {
                if (is_string($c[$from] ?? null) && in_array($c[$from], $names, true)) {
                    $step[$to] = $c[$from];
                }
            }
            // Lot 13, PR 13.1: Enriched Mirror N1 fields from Rust agent (`viewport`, `hotspot_rect`, `expected_input`, `action`).
            $vp = $c['viewport'] ?? null;
            $vw = 1280;
            $vh = 720;
            if (is_array($vp) && count($vp) === 2 && is_numeric($vp[0] ?? null) && is_numeric($vp[1] ?? null)) {
                $vw = max(1, min(7680, (int) $vp[0]));
                $vh = max(1, min(4320, (int) $vp[1]));
                $step['viewport'] = [$vw, $vh];
            }
            if (is_array($c['hotspot_rect'] ?? null)) {
                [$hotspot, $norm] = SimulationBuilder::resolveRects(['hotspot_rect' => $c['hotspot_rect']], $vw, $vh);
                if ($hotspot !== null) {
                    $step['hotspot_rect'] = $hotspot;
                    $step['norm_rect'] = $norm;
                }
            }
            if (is_string($c['action'] ?? null) && trim($c['action']) !== '') {
                $step['action'] = mb_substr(trim($c['action']), 0, 32);
            }
            if (is_string($c['expected_input'] ?? null) && trim($c['expected_input']) !== '') {
                $sc = is_array($scenarioSteps[$c['step'] - 1] ?? null) ? $scenarioSteps[$c['step'] - 1] : [];
                $context = trim(
                    (is_string($sc['cible'] ?? null) ? $sc['cible'] : '')
                    . ' '
                    . (is_string($sc['attendu'] ?? null) ? $sc['attendu'] : '')
                    . ' '
                    . (is_string($c['label'] ?? null) ? $c['label'] : ''),
                );
                $safeInput = SimulationBuilder::sanitizeExpectedInput($c['expected_input'], $context);
                if ($safeInput !== null) {
                    $step['expected_input'] = $safeInput;
                }
            }
            if ($step !== []) {
                $kept[(string) $c['step']] = $step;
            }
        }

        if (in_array('telemetry.json', $names, true)) {
            $kept['_telemetry'] = ['file' => 'telemetry.json'];
        }

        return $kept;
    }

    /**
     * Lot 14, PR 14.4: Server-side defense-in-depth redaction of captured step metadata
     * when the workspace has automatic PII blur enabled.
     *
     * @param array<string, array<string, mixed>> $captured
     * @return array<string, array<string, mixed>>
     */
    public static function redactCapturedPii(array $captured): array
    {
        foreach ($captured as $key => $step) {
            if (!is_array($step)) {
                continue;
            }
            foreach (['label', 'title', 'summary'] as $field) {
                if (isset($step[$field]) && is_string($step[$field])) {
                    $step[$field] = PiiRedactor::redactText($step[$field]);
                }
            }
            if (isset($step['expected_input']) && is_string($step['expected_input']) && PiiRedactor::containsPii($step['expected_input'])) {
                unset($step['expected_input']);
                $step['redacted'] = true;
            }
            $captured[$key] = $step;
        }

        return $captured;
    }

    /**
     * Assembles the parts once every one is there, each of the expected size:
     * the video then waits for the worker.
     *
     * @throws MediaConflict parts missing, or the assembled file is not the one announced
     */
    public function complete(MediaAssetEntity $asset): void
    {
        if ($asset->getStatus() !== MediaAssetEntity::UPLOADING) {
            return;
        }
        $uploadId = (string) $asset->getUploadId();
        $held = $this->store->parts($asset->sourceKey(), $uploadId);
        $etags = [];
        for ($n = 1; $n <= $this->partCount($asset); $n++) {
            if (!isset($held[$n]) || $held[$n]['size'] !== $this->partSize($asset, $n)) {
                throw new MediaConflict(MediaConflict::PARTS_MISSING);
            }
            $etags[$n] = $held[$n]['etag'];
        }
        $this->store->complete($asset->sourceKey(), $uploadId, $etags);
        if ($this->store->size($asset->sourceKey()) !== $asset->getSize()) {
            throw new MediaConflict(MediaConflict::PARTS_MISSING);
        }
        $asset->uploaded();
        $this->simulationBuilder?->buildForAsset($asset);
        $this->em->flush();
    }

    /** The video that will not come: its parts go, the quota comes back. */
    public function fail(MediaAssetEntity $asset, string $reason): void
    {
        if ($asset->getStatus() === MediaAssetEntity::FAILED) {
            return;
        }
        if ($asset->getUploadId() !== null) {
            $this->store->abort($asset->sourceKey(), $asset->getUploadId());
        }
        $this->store->deletePrefix($asset->prefix());
        if (!$asset->is2d()) {
            $workspace = $asset->getWorkspace();
            $this->quotas->release($workspace, Quota::STORAGE_BYTES, $asset->getSize());
        }
        $asset->fail($reason);
        $this->em->flush();
    }

    public function partCount(MediaAssetEntity $asset): int
    {
        return (int) ceil($asset->getSize() / self::PART_BYTES);
    }

    private function partSize(MediaAssetEntity $asset, int $n): int
    {
        return $n < $this->partCount($asset) ? self::PART_BYTES : $asset->getSize() - ($n - 1) * self::PART_BYTES;
    }

    /**
     * The chapters as the agent timed them: one per step, in order, inside the
     * video. Anything else is refused rather than shown wrong.
     *
     * The click of a step (`click_ms`, lot 5) is optional: none for typing
     * or a key, and agents before lot 5 send none.
     *
     * @return list<array{step:int,start_ms:int,end_ms:int,click_ms?:int}>
     */
    public static function chapters(mixed $chapters, int $durationMs, int $steps, bool $partial = false): array
    {
        if (!is_array($chapters) || !array_is_list($chapters) || count($chapters) > max($steps, 1) * 2) {
            throw new InvalidArgumentException('Les chapitres sont une liste, une entrée par étape.');
        }
        $clean = [];
        $previous = 0;
        $seenSteps = [];
        foreach ($chapters as $chapter) {
            $step = is_array($chapter) ? ($chapter['step'] ?? null) : null;
            $start = is_array($chapter) ? ($chapter['start_ms'] ?? null) : null;
            $end = is_array($chapter) ? ($chapter['end_ms'] ?? null) : null;
            $click = is_array($chapter) ? ($chapter['click_ms'] ?? null) : null;
            $valid = is_int($step) && is_int($start) && is_int($end) && $step >= 1 && ($steps === 0 || $step <= $steps)
                && $start >= $previous && $end >= $start && $end <= $durationMs
                && ($click === null || (is_int($click) && $click >= 0 && $click <= $durationMs))
                && (!$partial || !isset($seenSteps[$step]));
            if (!$valid) {
                throw new InvalidArgumentException('Un chapitre doit suivre le précédent, dans la durée de la vidéo.');
            }
            $seenSteps[$step] = true;
            $clean[] = ['step' => $step, 'start_ms' => $start, 'end_ms' => $end] + ($click === null ? [] : ['click_ms' => $click]);
            $previous = $start;
        }

        return $clean;
    }
}
