<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Agent\Infrastructure\MediaStore;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;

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
    public function start(AgentRunEntity $run, int $size, string $sha256, int $durationMs, mixed $chapters): MediaAssetEntity
    {
        if ($run->getKind() !== AgentRunKind::RECORDING || !in_array($run->getStatus(), [AgentRunStatus::RUNNING, AgentRunStatus::SUCCEEDED], true)) {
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
        $chapters = self::chapters($chapters, $durationMs, count($run->getTrainingRequest()->getCurrentScenario()?->getScenario()['etapes'] ?? []));

        $asset = $this->ofRun($run);
        if ($asset !== null) {
            if ($asset->getSize() !== $size || $asset->getSha256() !== $sha256) {
                throw new MediaConflict(MediaConflict::ANOTHER_FILE);
            }

            return $asset;
        }

        $workspace = $run->getTrainingRequest()->getWorkspace();
        $seconds = (int) ceil($durationMs / 1000);
        if (!$this->quotas->consume($workspace, Quota::VIDEO_SECONDS, $seconds)) {
            throw new MediaConflict(MediaConflict::QUOTA);
        }
        if (!$this->quotas->consume($workspace, Quota::STORAGE_BYTES, $size)) {
            $this->quotas->release($workspace, Quota::VIDEO_SECONDS, $seconds);
            throw new MediaConflict(MediaConflict::QUOTA);
        }

        $asset = new MediaAssetEntity($run, $size, $sha256, $durationMs, $chapters);
        $asset->startUpload($this->store->createUpload($asset->sourceKey()));
        $this->em->persist($asset);
        $this->em->flush();

        return $asset;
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
        ];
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
        $workspace = $asset->getWorkspace();
        $this->quotas->release($workspace, Quota::VIDEO_SECONDS, max(1, (int) ceil($asset->getDurationMs() / 1000)));
        $this->quotas->release($workspace, Quota::STORAGE_BYTES, $asset->getSize());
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
    public static function chapters(mixed $chapters, int $durationMs, int $steps): array
    {
        if (!is_array($chapters) || !array_is_list($chapters) || count($chapters) > max($steps, 1) * 2) {
            throw new InvalidArgumentException('Les chapitres sont une liste, une entrée par étape.');
        }
        $clean = [];
        $previous = 0;
        foreach ($chapters as $chapter) {
            $step = is_array($chapter) ? ($chapter['step'] ?? null) : null;
            $start = is_array($chapter) ? ($chapter['start_ms'] ?? null) : null;
            $end = is_array($chapter) ? ($chapter['end_ms'] ?? null) : null;
            $click = is_array($chapter) ? ($chapter['click_ms'] ?? null) : null;
            $valid = is_int($step) && is_int($start) && is_int($end) && $step >= 1 && ($steps === 0 || $step <= $steps)
                && $start >= $previous && $end >= $start && $end <= $durationMs
                && ($click === null || (is_int($click) && $click >= 0 && $click <= $durationMs));
            if (!$valid) {
                throw new InvalidArgumentException('Un chapitre doit suivre le précédent, dans la durée de la vidéo.');
            }
            $clean[] = ['step' => $step, 'start_ms' => $start, 'end_ms' => $end] + ($click === null ? [] : ['click_ms' => $click]);
            $previous = $start;
        }

        return $clean;
    }
}
