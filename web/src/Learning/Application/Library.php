<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Agent\Infrastructure\MediaStore;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Domain\Entities\CategoryEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\SoftwareEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The library of a company (lot 6, palier 1): its tutorials that have a
 * video ready, each a draft until a creator publishes it. Read under the
 * scope of the workspace: every query here is the company's own.
 */
class Library
{
    private const OFFICE = ['word' => 'Word', 'excel' => 'Excel', 'powerpoint' => 'PowerPoint', 'access' => 'Access'];

    public function __construct(
        private EntityManagerInterface $em,
        private MediaPlayback $playback,
        private MediaStore $store,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * Every tutorial with a ready video, the latest first, with its lesson when it has one.
     *
     * @return list<array<string,mixed>>
     */
    public function items(): array
    {
        $videos = $this->em->getRepository(MediaAssetEntity::class)->findBy(['status' => MediaAssetEntity::READY], ['createdAt' => 'DESC', 'id.value' => 'DESC']);
        $lessons = [];
        foreach ($this->em->getRepository(LessonEntity::class)->findAll() as $lesson) {
            $lessons[(string) $lesson->getTrainingRequest()->getId()] = $lesson;
        }

        $items = [];
        foreach ($videos as $video) {
            $key = (string) $video->getTrainingRequest()->getId();
            // The latest ready video of a request is the one the library shows.
            $items[$key] ??= $this->view($video, $lessons[$key] ?? null);
        }

        return array_values($items);
    }

    /** The latest ready video of a request: without one, a tutorial is not in the library. */
    public function latest(TrainingRequestEntity $request): ?MediaAssetEntity
    {
        return $this->em->getRepository(MediaAssetEntity::class)
            ->findOneBy(['trainingRequest' => $request, 'status' => MediaAssetEntity::READY], ['createdAt' => 'DESC']);
    }

    /**
     * What a creator changes on a tutorial: its words, where it is filed, its state.
     * The lesson is made at the first change.
     *
     * @param array<string,mixed> $changes title, description, software_id, category_id, status
     * @return array<string,mixed>
     */
    public function edit(TrainingRequestEntity $request, UserEntity $user, array $changes): array
    {
        $video = $this->latest($request) ?? throw new InvalidArgumentException('This tutorial has no video ready.');
        $lesson = $this->em->getRepository(LessonEntity::class)->findOneBy(['trainingRequest' => $request]);
        if (!$lesson instanceof LessonEntity) {
            $title = mb_substr($this->playback->tutorialTitle($video), 0, LessonEntity::TITLE_MAX);
            $lesson = new LessonEntity($video, $title, $this->softwareOf($request));
            $this->em->persist($lesson);
        }

        if (array_key_exists('title', $changes)) {
            $lesson->entitle(is_string($changes['title']) ? $changes['title'] : '');
        }
        if (array_key_exists('description', $changes)) {
            $lesson->describe(is_string($changes['description']) ? $changes['description'] : null);
        }
        if (array_key_exists('software_id', $changes) || array_key_exists('category_id', $changes)) {
            $workspace = $lesson->getWorkspace();
            $lesson->file(
                array_key_exists('software_id', $changes)
                    ? $this->filed(SoftwareEntity::class, $changes['software_id'], $workspace)
                    : $lesson->getSoftware(),
                array_key_exists('category_id', $changes)
                    ? $this->filed(CategoryEntity::class, $changes['category_id'], $workspace)
                    : $lesson->getCategory(),
            );
        }
        $status = $changes['status'] ?? null;
        if ($status !== null) {
            if (!in_array($status, LessonEntity::STATUSES, true)) {
                throw new InvalidArgumentException('The state is draft, published or archived.');
            }
            if ($status === LessonEntity::PUBLISHED) {
                $lesson->publish($video, $user);
            } else {
                $lesson->withdraw($status === LessonEntity::ARCHIVED);
            }
            $this->audit->recordBestEffort(
                "learning.lesson.$status",
                'success',
                'user',
                (string) $user->getId(),
                'lesson',
                (string) $lesson->getId(),
                (string) $lesson->getWorkspace()->getId(),
                ['video' => (string) $video->getId()],
            );
        }
        $this->em->flush();

        return $this->view($video, $lesson);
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
        return array_map(self::softwareView(...), $this->em->getRepository(SoftwareEntity::class)->findBy([], ['name' => 'ASC']));
    }

    /** @return list<array<string,mixed>> */
    public function categories(): array
    {
        $all = $this->em->getRepository(CategoryEntity::class)->findBy([], ['position' => 'ASC', 'name' => 'ASC']);

        return array_map(self::categoryView(...), $all);
    }

    /** @return array<string,mixed> */
    public function addCategory(WorkspaceEntity $workspace, string $name): array
    {
        $category = new CategoryEntity($workspace, $name, count($this->em->getRepository(CategoryEntity::class)->findAll()));
        $this->unique(CategoryEntity::class, ['name' => $category->getName()], null);
        $this->em->persist($category);
        $this->em->flush();

        return self::categoryView($category);
    }

    /** @return array<string,mixed> */
    public function renameCategory(CategoryEntity $category, string $name): array
    {
        $category->rename($name);
        $this->unique(CategoryEntity::class, ['name' => $category->getName()], $category->getId());
        $this->em->flush();

        return self::categoryView($category);
    }

    /** Its lessons stay, without a category. */
    public function removeCategory(CategoryEntity $category): void
    {
        $this->em->remove($category);
        $this->em->flush();
    }

    /** @return array<string,mixed> */
    public function renameSoftware(SoftwareEntity $software, string $name): array
    {
        $software->rename($name);
        $this->unique(SoftwareEntity::class, ['kind' => $software->getKind(), 'name' => $software->getName()], $software->getId());
        $this->em->flush();

        return self::softwareView($software);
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

    /** @return array<string,mixed> */
    private function view(MediaAssetEntity $latest, ?LessonEntity $lesson): array
    {
        $request = $latest->getTrainingRequest();
        $poster = $latest->getOutput()['poster'] ?? null;
        $software = $lesson?->getSoftware();
        $category = $lesson?->getCategory();

        return [
            'request_id' => (string) $request->getId(),
            'lesson_id' => $lesson === null ? null : (string) $lesson->getId(),
            'title' => $lesson?->getTitle() ?? $this->playback->tutorialTitle($latest),
            'description' => $lesson?->getDescription(),
            'status' => $lesson?->getStatus() ?? LessonEntity::DRAFT,
            'software' => $software === null ? null : self::softwareView($software),
            // Before its lesson exists, a tutorial shows the software it was asked for.
            'software_kind' => $request->getSoftware()->value,
            'category' => $category === null ? null : self::categoryView($category),
            'video_id' => (string) $latest->getId(),
            'duration_ms' => $latest->getDurationMs(),
            'poster_url' => is_string($poster)
                ? $this->store->getUrl($latest->prefix() . 'hls/' . $poster, MediaPlayback::LINK_SECONDS)
                : null,
            'published_at' => $lesson?->getPublishedAt()?->getTimestamp(),
            // Filmed again since it was published: the catalogue still shows the former video.
            'newer_video' => $lesson !== null && $lesson->isPublished() && !$lesson->getVideo()->getId()->equals($latest->getId()),
            'created_at' => $request->getCreatedAt()->getTimestamp(),
        ];
    }

    /** @return array<string,mixed> */
    private static function softwareView(SoftwareEntity $s): array
    {
        return ['id' => (string) $s->getId(), 'name' => $s->getName(), 'kind' => $s->getKind()->value];
    }

    /** @return array<string,mixed> */
    private static function categoryView(CategoryEntity $c): array
    {
        return ['id' => (string) $c->getId(), 'name' => $c->getName(), 'position' => $c->getPosition()];
    }
}
