<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\ScenarioPreviewEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\TrainingScenarioEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use File\Infrastructure\FileService;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Shared\Infrastructure\FileSystem\PrivateStorageInterface;
use Throwable;

/**
 * The temporary encrypted store of the previews (brief, differentiator 3): the
 * reduced screens of a rehearsal, for the creator to review in the canvas.
 * Erased once they are no longer needed: the other versions when one is
 * validated, all of them when the recording ends or the request is rejected,
 * and whatever is left after IDLE_DAYS.
 */
class ScenarioPreviews
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const IDLE_DAYS = 30;

    public function __construct(
        private EntityManagerInterface $em,
        private PrivateStorageInterface $storage,
        private EncrypterInterface $encrypter,
        private FileService $files,
    ) {
    }

    /** The preview of one step, replacing an earlier one of the same run. */
    public function store(AgentRunEntity $run, int $step, string $png): ScenarioPreviewEntity
    {
        $request = $run->getTrainingRequest();
        // A rehearsal plays the current version; an exploration has none yet (attach()).
        $scenario = $run->getKind() === AgentRunKind::EXPLORATION ? null : $request->getCurrentScenario();

        $old = $this->em->getRepository(ScenarioPreviewEntity::class)->findOneBy(['run' => $run, 'step' => $step]);
        if ($old instanceof ScenarioPreviewEntity) {
            $this->remove($old);
            // Doctrine inserts before it deletes: the old row must be gone before the new one takes its place.
            $this->em->flush();
        }

        $workspace = $request->getWorkspace();
        $key = sprintf('previews/%s/%s', $workspace->getId(), bin2hex(random_bytes(16)));
        $sha256 = hash('sha256', $png);
        $this->storage->write($key, $this->encrypter->encrypt($png, self::context($key)));

        $file = new FileEntity($workspace, new Storage(PrivateStorageInterface::LOOKUP_KEY), new ObjectKey($key), new Url(null), new Size(strlen($png)));
        $this->em->persist($file);
        $preview = new ScenarioPreviewEntity($run, $scenario, $step, $file, $sha256);
        $this->em->persist($preview);
        $this->em->flush();

        return $preview;
    }

    /** The scenario an exploration proposed takes the previews it sent while rehearsing it. */
    public function attach(AgentRunEntity $run, TrainingScenarioEntity $scenario): void
    {
        foreach ($this->em->getRepository(ScenarioPreviewEntity::class)->findBy(['run' => $run, 'scenario' => null]) as $preview) {
            $preview->attachTo($scenario);
        }
        $this->em->flush();
    }

    /**
     * The latest preview of each step of a version.
     *
     * @return array<int,ScenarioPreviewEntity> By step.
     */
    public function of(TrainingScenarioEntity $scenario): array
    {
        $byStep = [];
        foreach ($this->em->getRepository(ScenarioPreviewEntity::class)->findBy(['scenario' => $scenario], ['createdAt' => 'ASC']) as $preview) {
            $byStep[$preview->getStep()] = $preview;
        }
        ksort($byStep);

        return $byStep;
    }

    public function read(ScenarioPreviewEntity $preview): string
    {
        $key = $preview->getFile()->getObjectKey()->value;

        return $this->encrypter->decrypt($this->storage->read($key), self::context($key));
    }

    /** Validated: only this version can still be filmed, the others go. */
    public function keepOnly(TrainingRequestEntity $request, TrainingScenarioEntity $kept): void
    {
        $this->erase(array_filter(
            $this->ofRequest($request),
            static fn(ScenarioPreviewEntity $p): bool => $p->getScenario()?->getId()->equals($kept->getId()) !== true,
        ));
    }

    /** Filmed or rejected: the request needs no preview anymore. */
    public function eraseAll(TrainingRequestEntity $request): void
    {
        $this->erase($this->ofRequest($request));
    }

    /** Whatever a request left behind. Across companies: this runs from the scheduler. */
    public function eraseIdle(): int
    {
        $before = new DateTimeImmutable(sprintf('-%d days', self::IDLE_DAYS));
        $idle = $this->em->createQueryBuilder()->select('p')->from(ScenarioPreviewEntity::class, 'p')
            ->where('p.createdAt < :before')->setParameter('before', $before)->getQuery()->getResult();

        return $this->erase($idle);
    }

    /** @return list<ScenarioPreviewEntity> */
    private function ofRequest(TrainingRequestEntity $request): array
    {
        $runs = $this->em->getRepository(AgentRunEntity::class)->findBy(['trainingRequest' => $request]);

        return $runs === [] ? [] : $this->em->getRepository(ScenarioPreviewEntity::class)->findBy(['run' => $runs]);
    }

    /** @param array<ScenarioPreviewEntity> $previews */
    private function erase(array $previews): int
    {
        foreach ($previews as $preview) {
            $this->remove($preview);
        }
        $this->em->flush();

        return count($previews);
    }

    private function remove(ScenarioPreviewEntity $preview): void
    {
        $file = $preview->getFile();
        try {
            $this->files->delete($file);
        } catch (Throwable) {
            // The row goes all the same: an object left behind cannot be read without its key and context.
        }
        $this->em->remove($preview);
        $this->em->remove($file);
    }

    private static function context(string $key): string
    {
        return 'scenario_preview:' . $key;
    }
}
