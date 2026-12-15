<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\MediaPlayback;
use Agent\Application\TutorialReplays;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\Entities\TutorialReplayEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Throwable;
use Learning\Domain\Entities\CategoryEntity;
use Learning\Domain\Entities\SoftwareEntity;
use Learning\Domain\Entities\TutorialEntity;
use Shared\Domain\ValueObjects\Id;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The library of a company (lot 6, palier 1): the tutorials of the agent
 * that have a video ready, filed with their words and their software, for a
 * creator to put in a course. Nothing here is shown to a learner: a course is
 * what is published. Read under the scope of the workspace.
 */
class Library
{
    private const OFFICE = ['word' => 'Word', 'excel' => 'Excel', 'powerpoint' => 'PowerPoint', 'access' => 'Access'];

    public function __construct(
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
        private MediaStore $store,
    ) {
    }

    /**
     * Every tutorial with a ready video, the latest first, with how it is filed.
     *
     * @return list<array<string,mixed>>
     */
    public function items(): array
    {
        $videos = $this->em->getRepository(MediaAssetEntity::class)
            ->findBy(['status' => MediaAssetEntity::READY, 'reviewStatus' => null], ['createdAt' => 'DESC', 'id.value' => 'DESC']);
        $filed = [];
        foreach ($this->em->getRepository(TutorialEntity::class)->findAll() as $tutorial) {
            $filed[(string) $tutorial->getTrainingRequest()->getId()] = $tutorial;
        }
        $activeReplays = [];
        foreach (
            $this->em->getRepository(TutorialReplayEntity::class)->findBy(
                ['status' => TutorialReplayEntity::ACTIVE_STATUSES],
                ['createdAt' => 'DESC', 'id.value' => 'DESC'],
            ) as $replay
        ) {
            $reqId = (string) $replay->getTrainingRequest()->getId();
            $activeReplays[$reqId] ??= $replay;
        }

        $items = [];
        foreach ($videos as $video) {
            $key = (string) $video->getTrainingRequest()->getId();
            // The latest active ready video of a request is the one the library shows.
            $items[$key] ??= $this->view($video, $filed[$key] ?? null, $activeReplays[$key] ?? null);
        }

        return array_values($items);
    }

    /** The latest active (non-candidate) ready video of a request: without one, a tutorial is not in the library. */
    public function latest(TrainingRequestEntity $request): ?MediaAssetEntity
    {
        return $this->em->getRepository(MediaAssetEntity::class)
            ->findOneBy(['trainingRequest' => $request, 'status' => MediaAssetEntity::READY, 'reviewStatus' => null], ['createdAt' => 'DESC', 'id.value' => 'DESC']);
    }

    /** The title a tutorial was made with: the one of its conversation, or of its request. */
    public function titleOf(MediaAssetEntity $video): string
    {
        return $this->playback->tutorialTitle($video);
    }

    /**
     * What a creator changes on a tutorial: its words, its software, archived or not.
     * It is filed at the first change.
     *
     * @param array<string,mixed> $changes title, description, software_id, archived
     * @return array<string,mixed>
     */
    public function edit(TrainingRequestEntity $request, array $changes): array
    {
        $video = $this->latest($request) ?? throw new InvalidArgumentException('This tutorial has no video ready.');
        $tutorial = $this->em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request]);
        if (!$tutorial instanceof TutorialEntity) {
            $title = mb_substr($this->playback->tutorialTitle($video), 0, TutorialEntity::TITLE_MAX);
            $tutorial = new TutorialEntity($request, $title, $this->softwareOf($request));
            $this->em->persist($tutorial);
        }

        if (array_key_exists('title', $changes)) {
            $tutorial->entitle(is_string($changes['title']) ? $changes['title'] : '');
        }
        if (array_key_exists('description', $changes)) {
            $tutorial->describe(is_string($changes['description']) ? $changes['description'] : null);
        }
        if (array_key_exists('software_id', $changes)) {
            $tutorial->file($this->filed(SoftwareEntity::class, $changes['software_id'], $tutorial->getWorkspace()));
        }
        if (array_key_exists('archived', $changes)) {
            if (!is_bool($changes['archived'])) {
                throw new InvalidArgumentException('archived is true or false.');
            }
            $tutorial->archive($changes['archived']);
        }
        $this->em->flush();

        return $this->view($video, $tutorial);
    }

    /**
     * The software of a request in the company's list, made at its first tutorial:
     * Word, the name the creator gave the application, or the host of the site.
     */
    public function softwareOf(TrainingRequestEntity $request): SoftwareEntity
    {
        $kind = $request->getSoftware();
        $name = match ($kind) {
            TrainingSoftware::WEB => (string) (parse_url((string) $request->getUrl(), PHP_URL_HOST) ?: 'Site web'),
            TrainingSoftware::APPLICATION => trim((string) $request->getApplication()) ?: 'Autre logiciel',
            TrainingSoftware::INGESTED_VIDEO => trim((string) $request->getApplication()) ?: 'Vidéo importée',
            TrainingSoftware::ANIMATION_2D => 'Animation 2D',
            default => self::OFFICE[$kind->value] ?? 'Autre',
        };
        // A place on the workstation (C:\...\logiciel.exe) is named by its file.
        if ($kind === TrainingSoftware::APPLICATION && preg_match('#[\\\\/]([^\\\\/]+?)(\.exe)?$#i', $name, $m) === 1) {
            $name = $m[1];
        }
        $name = mb_substr((string) preg_replace('/^www\./', '', $name), 0, SoftwareEntity::NAME_MAX);

        $found = $this->em->getRepository(SoftwareEntity::class)->findOneBy(['kind' => $kind, 'name' => $name]);
        if ($found instanceof SoftwareEntity) {
            return $found;
        }
        $software = new SoftwareEntity($request->getWorkspace(), $kind, $name);
        $this->em->persist($software);

        return $software;
    }

    /** @return list<array<string,mixed>> */
    public function software(): array
    {
        $all = $this->em->getRepository(SoftwareEntity::class)->findBy([], ['name' => 'ASC']);
        $outdated = $this->outdatedCounts($all);

        return array_map(
            static fn(SoftwareEntity $s): array => self::softwareView($s, $outdated[(string) $s->getId()] ?? 0),
            $all,
        );
    }

    /**
     * The categories then their sub-categories, each in its order.
     *
     * @return list<array<string,mixed>>
     */
    public function categories(): array
    {
        $all = $this->em->getRepository(CategoryEntity::class)->findBy([], ['position' => 'ASC', 'name' => 'ASC']);

        return array_map(self::categoryView(...), $all);
    }

    /** @return array<string,mixed> */
    public function addCategory(WorkspaceEntity $workspace, string $name, mixed $parent = null): array
    {
        $parent = $this->filed(CategoryEntity::class, $parent, $workspace);
        $siblings = $this->em->getRepository(CategoryEntity::class)->findBy(['parent' => $parent]);
        $category = new CategoryEntity($workspace, $name, count($siblings), $parent);
        $this->unique(CategoryEntity::class, ['parent' => $parent, 'name' => $category->getName()], null);
        $this->em->persist($category);
        $this->em->flush();

        return self::categoryView($category);
    }

    /** @return array<string,mixed> */
    public function renameCategory(CategoryEntity $category, string $name): array
    {
        $category->rename($name);
        $this->unique(CategoryEntity::class, ['parent' => $category->getParent(), 'name' => $category->getName()], $category->getId());
        $this->em->flush();

        return self::categoryView($category);
    }

    /** Its sub-categories go with it; what was filed under them stays, without a category. */
    public function removeCategory(CategoryEntity $category): void
    {
        $this->em->remove($category);
        $this->em->flush();
    }

    /** Removes a tracked software; tutorials and courses filed under it stay, without a software. */
    public function removeSoftware(SoftwareEntity $software): void
    {
        $this->em->remove($software);
        $this->em->flush();
    }

    /**
     * Permanently deletes a tutorial, its media assets, scenarios, replays and bucket files.
     * Refused while any course lesson still uses one of its videos so courses are never broken silently.
     */
    public function removeTutorial(TrainingRequestEntity $request): void
    {
        $reqBytes = $request->getId()->getValue()->getBytes();
        $usedCount = (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM lesson l JOIN media_asset m ON m.id = l.media_asset_id WHERE m.training_request_id = ?',
            [$reqBytes],
            [ParameterType::BINARY],
        );
        if ($usedCount > 0) {
            throw new InvalidArgumentException(
                'Ce tutoriel est utilisé dans une formation : retirez-le d’abord de la formation ou archivez-le.'
            );
        }

        $assets = $this->em->getRepository(MediaAssetEntity::class)->findBy(['trainingRequest' => $request]);
        $prefixes = array_map(static fn(MediaAssetEntity $a): string => $a->prefix(), $assets);

        $this->em->remove($request);
        $this->em->flush();

        if ($this->store->isConfigured()) {
            foreach ($prefixes as $prefix) {
                try {
                    $this->store->deletePrefix($prefix);
                } catch (Throwable) {
                    // Best-effort bucket cleanup after DB commit.
                }
            }
        }
    }

    /** @return array<string,mixed> */
    public function renameSoftware(SoftwareEntity $software, string $name): array
    {
        return $this->updateSoftware($software, $name, null, false);
    }

    /** @return array<string,mixed> */
    public function updateSoftware(SoftwareEntity $software, ?string $name, ?string $version, bool $hasVersion): array
    {
        if ($name !== null) {
            $software->rename($name);
            $this->unique(SoftwareEntity::class, ['kind' => $software->getKind(), 'name' => $software->getName()], $software->getId());
        }
        if ($hasVersion) {
            $software->bumpVersion($version);
        }
        $this->em->flush();

        $outdated = $this->outdatedCounts([$software]);

        return self::softwareView($software, $outdated[(string) $software->getId()] ?? 0);
    }

    /**
     * A software or a category of this company by its id; null for none.
     *
     * @template T of SoftwareEntity|CategoryEntity
     * @param class-string<T> $class
     * @return T|null
     */
    public function filed(string $class, mixed $id, WorkspaceEntity $workspace): ?object
    {
        if ($id === null || $id === '') {
            return null;
        }
        $found = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->em->find($class, new Id($id)) : null;
        // The id of another company finds nothing, whatever the scope says.
        if ($found === null || !$found->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('This software or category does not exist.');
        }

        return $found;
    }

    /**
     * @param class-string<SoftwareEntity|CategoryEntity> $class
     * @param array<string,mixed> $by
     */
    private function unique(string $class, array $by, ?Id $self): void
    {
        $other = $this->em->getRepository($class)->findOneBy($by);
        if ($other !== null && ($self === null || !$other->getId()->equals($self))) {
            throw new InvalidArgumentException('This name is already taken.');
        }
    }

    /**
     * Counts non-archived tutorials per software whose latest active video is behind the software's current version.
     *
     * @param list<SoftwareEntity> $softwares
     * @return array<string,int>
     */
    private function outdatedCounts(array $softwares): array
    {
        $versionBySoftware = [];
        foreach ($softwares as $s) {
            if ($s->getVersion() !== null) {
                $versionBySoftware[(string) $s->getId()] = $s->getVersion();
            }
        }
        if ($versionBySoftware === []) {
            return [];
        }

        $latestByReq = [];
        foreach (
            $this->em->getRepository(MediaAssetEntity::class)->findBy(
                ['status' => MediaAssetEntity::READY, 'reviewStatus' => null],
                ['createdAt' => 'DESC', 'id.value' => 'DESC'],
            ) as $video
        ) {
            $reqId = (string) $video->getTrainingRequest()->getId();
            $latestByReq[$reqId] ??= $video;
        }

        $counts = [];
        foreach ($this->em->getRepository(TutorialEntity::class)->findBy(['archivedAt' => null]) as $tutorial) {
            $sw = $tutorial->getSoftware();
            if ($sw === null) {
                continue;
            }
            $swId = (string) $sw->getId();
            if (!isset($versionBySoftware[$swId])) {
                continue;
            }
            $video = $latestByReq[(string) $tutorial->getTrainingRequest()->getId()] ?? null;
            if ($video !== null && !$video->is2d() && $video->getSoftwareVersion() !== $versionBySoftware[$swId]) {
                $counts[$swId] = ($counts[$swId] ?? 0) + 1;
            }
        }

        return $counts;
    }

    /** @return array<string,mixed> */
    private function view(MediaAssetEntity $latest, ?TutorialEntity $tutorial, ?TutorialReplayEntity $activeReplay = null): array
    {
        $request = $latest->getTrainingRequest();
        $poster = $latest->getOutput()['poster'] ?? null;
        $software = $tutorial?->getSoftware();

        return [
            'request_id' => (string) $request->getId(),
            'tutorial_id' => $tutorial === null ? null : (string) $tutorial->getId(),
            'title' => $tutorial?->getTitle() ?? $this->playback->tutorialTitle($latest),
            'description' => $tutorial?->getDescription(),
            'archived' => $tutorial?->isArchived() ?? false,
            'software' => $software === null ? null : self::softwareView($software),
            // Before it is filed, a tutorial shows the software it was asked for.
            'software_kind' => $request->getSoftware()->value,
            'software_version' => $latest->getSoftwareVersion(),
            'freshness' => TutorialReplays::freshnessOf($latest, $software, $activeReplay),
            'active_replay' => $activeReplay === null ? null : [
                'id' => (string) $activeReplay->getId(),
                'status' => $activeReplay->getStatus(),
                'target_version' => $activeReplay->getTargetVersion(),
                'changed_steps' => $activeReplay->getChangedSteps(),
                'candidate_asset_id' => $activeReplay->getCandidateAsset() === null ? null : (string) $activeReplay->getCandidateAsset()->getId(),
            ],
            'video_id' => (string) $latest->getId(),
            'duration_ms' => $latest->getDurationMs(),
            'poster_url' => is_string($poster)
                ? $this->store->getUrl($latest->prefix() . 'hls/' . $poster, MediaPlayback::LINK_SECONDS)
                : null,
            'created_at' => $request->getCreatedAt()->getTimestamp(),
        ];
    }

    /** @return array<string,mixed> */
    private static function softwareView(SoftwareEntity $s, ?int $outdatedCount = null): array
    {
        $view = [
            'id' => (string) $s->getId(),
            'name' => $s->getName(),
            'kind' => $s->getKind()->value,
            'version' => $s->getVersion(),
            'version_updated_at' => $s->getVersionUpdatedAt()?->getTimestamp(),
        ];
        if ($outdatedCount !== null) {
            $view['outdated_count'] = $outdatedCount;
        }

        return $view;
    }

    /** @return array<string,mixed> */
    private static function categoryView(CategoryEntity $c): array
    {
        $parent = $c->getParent();

        return [
            'id' => (string) $c->getId(),
            'name' => $c->getName(),
            'parent_id' => $parent === null ? null : (string) $parent->getId(),
            'position' => $c->getPosition(),
        ];
    }
}
