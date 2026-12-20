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
use Doctrine\DBAL\ArrayParameterType;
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
    public function items(?int $limit = null, int $offset = 0, bool $sign = true): array
    {
        // Apply the same workspace filter to both aliases and hydrate only the latest eligible render.
        $newer = $this->em->createQueryBuilder()->select('1')->from(MediaAssetEntity::class, 'n')
            ->where('n.trainingRequest = v.trainingRequest AND n.status = :ready AND n.reviewStatus IS NULL')
            ->andWhere('n.createdAt > v.createdAt OR (n.createdAt = v.createdAt AND n.id.value > v.id.value)');
        $videos = $this->em->createQueryBuilder()->select('v', 'r')->from(MediaAssetEntity::class, 'v')
            ->join('v.trainingRequest', 'r')
            ->where('v.status = :ready AND v.reviewStatus IS NULL')
            ->andWhere('NOT EXISTS (' . $newer->getDQL() . ')')
            ->setParameter('ready', MediaAssetEntity::READY)
            ->orderBy('v.createdAt', 'DESC')->addOrderBy('v.id.value', 'DESC')
            ->setFirstResult(max(0, $offset))->setMaxResults($limit)
            ->getQuery()->getResult();
        return $this->views($videos, $sign);
    }

    /** @param list<MediaAssetEntity> $videos */
    private function views(array $videos, bool $sign = true): array
    {
        if ($videos === []) {
            return [];
        }
        $scope = ['trainingRequest' => array_map(
            static fn(MediaAssetEntity $video) => $video->getTrainingRequest(),
            $videos,
        )];
        $filed = [];
        foreach ($this->em->getRepository(TutorialEntity::class)->findBy($scope) as $tutorial) {
            $filed[(string) $tutorial->getTrainingRequest()->getId()] = $tutorial;
        }
        $activeReplays = [];
        foreach (
            $this->em->getRepository(TutorialReplayEntity::class)->findBy(
                ['status' => TutorialReplayEntity::ACTIVE_STATUSES] + $scope,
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
            $items[$key] ??= $this->view($video, $filed[$key] ?? null, $activeReplays[$key] ?? null, $sign);
        }

        return array_values($items);
    }

    public function gallery(WorkspaceEntity $workspace, string $state, string $query, string $sort, int $limit, int $offset): array
    {
        // The compact listing and its selected versions must describe the same snapshot.
        return $this->em->getConnection()->transactional(fn() => $this->galleryPage($workspace, $state, $query, $sort, $limit, $offset));
    }

    private function galleryPage(WorkspaceEntity $workspace, string $state, string $query, string $sort, int $limit, int $offset): array
    {
        $fold = static fn(string $s): string => mb_strtolower(strtr($s, [
            'é' => 'e','è' => 'e','ê' => 'e','ë' => 'e','à' => 'a','â' => 'a','ä' => 'a','ç' => 'c','ï' => 'i','î' => 'i',
            'ô' => 'o','ö' => 'o','ù' => 'u','û' => 'u','ü' => 'u','œ' => 'oe',
        ]));
        $words = preg_split('/\s+/u', $fold(mb_strtolower(mb_substr($query, 0, 200))), -1, PREG_SPLIT_NO_EMPTY);
        $counts = ['active' => 0, 'updates' => 0, 'archived' => 0];
        $matches = [];
        $catalogueCount = 0;
        foreach ($this->galleryRows($workspace) as $item) {
            ++$catalogueCount;
            $title = $item['filed_title'] ?? MediaPlayback::formatTutorialTitle(
                trim((string) $item['request_title']) ?: trim((string) $item['conversation_title']),
                (string) $item['prompt'],
            );
            $text = $fold(mb_strtolower($title . ' ' . ($item['software_name'] ?? '')));
            foreach ($words as $word) {
                if (!str_contains($text, $word)) {
                    continue 2;
                }
            }
            $tab = $item['archived_at'] !== null ? 'archived' : 'active';
            ++$counts[$tab];
            $update = $tab === 'active' && TutorialReplays::freshness(
                $item['recorded_version'],
                $item['current_version'],
                $item['replay_status'],
            ) !== 'up_to_date';
            if ($update) {
                ++$counts['updates'];
            }
            if ($tab === $state || ($state === 'updates' && $update)) {
                $matches[] = ['id' => $item['video_id'], 'title' => $title];
            }
        }
        if (in_array($sort, ['az', 'za'], true)) {
            $direction = $sort === 'za' ? -1 : 1;
            usort($matches, static fn($a, $b) => $direction * strnatcmp(
                $fold(mb_strtolower($a['title'])),
                $fold(mb_strtolower($b['title']))
            ));
        }
        $total = count($matches);
        $offset = min($offset, intdiv(max(0, $total - 1), $limit) * $limit);
        $ids = array_column(array_slice($matches, $offset, $limit), 'id');
        $page = $this->galleryItems($workspace, $ids);
        return ['object' => 'list', 'data' => $page, 'total' => $total, 'counts' => $counts, 'catalogue' => $catalogueCount,
            'offset' => $offset, 'next_offset' => $offset + $limit < $total ? $offset + $limit : null];
    }

    /** Only name and freshness fields are needed to select a page. Do not hydrate unrelated media or narration. */
    private function galleryRows(WorkspaceEntity $workspace): iterable
    {
        return $this->em->getConnection()->iterateAssociative(
            <<<'SQL'
            SELECT BIN_TO_UUID(v.id) AS video_id, f.archived_at, f.title AS filed_title,
                   r.title AS request_title, s.name AS software_name, v.software_version AS recorded_version,
                   s.version AS current_version,
                   CASE WHEN f.id IS NULL AND TRIM(COALESCE(r.title, '')) = '' THEN r.prompt END AS prompt,
                   CASE WHEN f.id IS NULL AND TRIM(COALESCE(r.title, '')) = '' THEN (
                       SELECT c.title FROM conversation c
                       WHERE c.workspace_id=v.workspace_id AND c.training_request_id=r.id
                       ORDER BY c.id LIMIT 1
                   ) END AS conversation_title,
                   (SELECT replay.status FROM tutorial_replay replay
                    WHERE replay.workspace_id=v.workspace_id AND replay.training_request_id=r.id
                      AND replay.status IN (?)
                    ORDER BY replay.created_at DESC, replay.id DESC LIMIT 1) AS replay_status
            FROM media_asset v
            JOIN training_request r ON r.id=v.training_request_id AND r.workspace_id=v.workspace_id
            LEFT JOIN tutorial f ON f.training_request_id=r.id AND f.workspace_id=v.workspace_id
            LEFT JOIN software s ON s.id=f.software_id AND s.workspace_id=v.workspace_id
            WHERE v.workspace_id=UUID_TO_BIN(?) AND v.status=? AND v.review_status IS NULL
              AND NOT EXISTS (
                  SELECT 1 FROM media_asset newer
                  WHERE newer.training_request_id=r.id AND newer.workspace_id=v.workspace_id
                    AND newer.status=v.status AND newer.review_status IS NULL
                    AND (newer.created_at>v.created_at OR (newer.created_at=v.created_at AND newer.id>v.id))
              )
            ORDER BY v.created_at DESC, v.id DESC
            SQL,
            [TutorialReplayEntity::ACTIVE_STATUSES, (string) $workspace->getId(), MediaAssetEntity::READY],
            [ArrayParameterType::STRING, ParameterType::STRING, ParameterType::STRING]
        );
    }

    /** @param list<string> $ids */
    private function galleryItems(WorkspaceEntity $workspace, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $videos = $this->em->createQueryBuilder()->select('v', 'r')
            ->from(MediaAssetEntity::class, 'v')->join('v.trainingRequest', 'r')
            ->where('v.workspace = :workspace AND v.id.value IN (:ids)')
            ->setParameter('workspace', $workspace->getId()->getValue()->getBytes(), ParameterType::BINARY)
            ->setParameter('ids', array_map(static fn(string $id) => (new Id($id))->getValue()->getBytes(), $ids), ArrayParameterType::BINARY)
            ->getQuery()->getResult();
        $byId = array_column($this->views($videos), null, 'video_id');
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
            }
        }

        return $ordered;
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
            default => self::OFFICE[$kind->value],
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
    private function view(MediaAssetEntity $latest, ?TutorialEntity $tutorial, ?TutorialReplayEntity $activeReplay = null, bool $sign = true): array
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
            'poster_url' => $sign && is_string($poster)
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
