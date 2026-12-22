<?php

declare(strict_types=1);

namespace Learning\Application;

use Agent\Application\MediaPlayback;
use Agent\Domain\Entities\MediaAssetEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Infrastructure\MediaStore;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use finfo;
use InvalidArgumentException;
use Learning\Domain\Entities\AssignmentEntity;
use Learning\Domain\Entities\CategoryEntity;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseFileEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LearningPathEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\LessonResourceEntity;
use Learning\Domain\Entities\SoftwareEntity;
use Learning\Domain\Entities\TutorialEntity;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The courses of a company (lot 6, palier 1): the sheet, the programme in
 * sections and lessons, and the state. Built by who makes the tutorials;
 * nothing here is read by a learner yet (palier 2). Read under the scope of
 * the workspace: every query is the company's own.
 */
class Courses
{
    /** A programme stays readable: no more sections and lessons than a person follows. */
    public const SECTIONS_MAX = 50;
    public const LESSONS_MAX = 300;
    public const RESOURCES_MAX = 20;

    /** The image of a course: sent small, drawn again by the platform, never served as it came. */
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    private const IMAGE_WIDTH = 1280;
    private const IMAGE_HEIGHT = 720;

    public function __construct(
        private EntityManagerInterface $em,
        private Library $library,
        private PathEnrollments $pathEnrollments,
        private MediaStore $store,
        private SecurityAuditTrail $audit,
        private CourseFiles $files,
        private CourseVideos $videos,
        private Quizzes $quizzes,
        private Roleplays $roleplays,
        private Webinars $webinars,
    ) {
    }

    /**
     * Every course, the latest changed first, with what its programme holds.
     *
     * @return list<array<string,mixed>>
     */
    public function all(): array
    {
        $courses = $this->em->createQueryBuilder()
            ->select('c', 'software', 'category')->from(CourseEntity::class, 'c')
            ->leftJoin('c.software', 'software')->leftJoin('c.category', 'category')
            ->orderBy('c.updatedAt', 'DESC')->addOrderBy('c.id.value', 'DESC')->getQuery()->getResult();
        if ($courses === []) {
            return [];
        }
        $metrics = $this->programmeMetrics($courses);

        return array_map(fn(CourseEntity $c): array => $this->summary($c, $metrics[(string) $c->getId()] ?? []), $courses);
    }

    /**
     * Only the metrics and the first poster belong in a card. Read file metadata
     * without hydrating the lesson text, narration or individual course sections.
     *
     * @param list<CourseEntity> $courses
     * @return array<string,array{lessons:int,planned:int,duration:int,poster:?string}>
     */
    private function programmeMetrics(array $courses): array
    {
        $ids = array_map(static fn(CourseEntity $c) => $c->getId()->getValue()->getBytes(), $courses);
        $metrics = [];
        // The course identifiers come from the scoped ORM query above. Every
        // association is constrained to that course's workspace as well.
        $rows = $this->em->getConnection()->iterateAssociative(<<<'SQL'
            SELECT BIN_TO_UUID(s.course_id) AS course_id, BIN_TO_UUID(s.workspace_id) AS workspace_id, l.type,
                   COALESCE(f.duration_ms, 0) + COALESCE(v.duration_ms, 0) AS duration_ms,
                   BIN_TO_UUID(f.id) AS file_id, IF(f.kind='video' AND f.status='ready'
                       AND JSON_TYPE(JSON_EXTRACT(f.output, '$.poster'))='STRING',
                       JSON_UNQUOTE(JSON_EXTRACT(f.output, '$.poster')), NULL) AS file_poster,
                   BIN_TO_UUID(v.id) AS video_id,
                   IF(JSON_TYPE(JSON_EXTRACT(v.output, '$.poster'))='STRING',
                       JSON_UNQUOTE(JSON_EXTRACT(v.output, '$.poster')), NULL) AS video_poster
            FROM course_section s
            JOIN lesson l ON l.course_section_id=s.id AND l.workspace_id=s.workspace_id
            LEFT JOIN course_file f ON f.id=l.course_file_id AND f.workspace_id=l.workspace_id
            LEFT JOIN media_asset v ON v.id=l.media_asset_id AND v.workspace_id=l.workspace_id
            WHERE s.course_id IN (?)
            ORDER BY l.id
            SQL, [$ids], [ArrayParameterType::BINARY]);
        foreach ($rows as $row) {
            $ws = $row['workspace_id'];
            $courseId = $row['course_id'];
            $metrics[$courseId] ??= ['lessons' => 0, 'planned' => 0, 'duration' => 0, 'poster' => null];
            ++$metrics[$courseId]['lessons'];
            $metrics[$courseId]['planned'] += (int) ($row['type'] === LessonEntity::PLANNED);
            $metrics[$courseId]['duration'] += (int) $row['duration_ms'];
            if ($row['file_poster'] !== null) {
                $metrics[$courseId]['poster'] ??= "media/{$ws}/course-files/{$row['file_id']}/hls/{$row['file_poster']}";
            } elseif ($row['video_poster'] !== null) {
                $metrics[$courseId]['poster'] ??= "media/{$ws}/{$row['video_id']}/hls/{$row['video_poster']}";
            }
        }

        return $metrics;
    }

    /**
     * The courses a video can be added to, found by the words of their title: a few lines, the latest changed first,
     * and how many there are in all. Made for a company with thousands of courses: nothing but these lines is read.
     *
     * @return array{data:list<array{id:string,title:string,status:string,planned_count:int}>,total:int}
     */
    public function search(string $query, int $limit = 20): array
    {
        $found = $this->em->createQueryBuilder()->from(CourseEntity::class, 'c')
            ->where('c.status <> :archived')->setParameter('archived', CourseEntity::ARCHIVED);
        foreach (array_slice(preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $i => $word) {
            $found->andWhere("c.title LIKE :w{$i}")->setParameter("w{$i}", '%' . addcslashes(mb_substr($word, 0, 60), '%_\\') . '%');
        }
        $total = (int) (clone $found)->select('COUNT(c.title)')->getQuery()->getSingleScalarResult();
        /** @var list<CourseEntity> $courses */
        $courses = $found->select('c')->orderBy('c.updatedAt', 'DESC')->setMaxResults(max(1, min(50, $limit)))->getQuery()->getResult();
        $planned = [];
        if ($courses !== []) {
            $rows = $this->em->createQueryBuilder()->select('IDENTITY(s.course) AS course, COUNT(l.title) AS n')
                ->from(LessonEntity::class, 'l')->join('l.section', 's')
                ->where('s.course IN (:courses)')->andWhere('l.type = :planned')
                ->setParameter('courses', $courses)->setParameter('planned', LessonEntity::PLANNED)
                ->groupBy('s.course')->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $planned[bin2hex((string) $row['course'])] = (int) $row['n'];
            }
        }

        return [
            'data' => array_map(static fn(CourseEntity $c): array => [
                'id' => (string) $c->getId(),
                'title' => $c->getTitle(),
                'status' => $c->getStatus(),
                'planned_count' => $planned[bin2hex($c->getId()->getValue()->getBytes())] ?? 0,
            ], $courses),
            'total' => $total,
        ];
    }

    /** @return array<string,mixed> */
    public function create(WorkspaceEntity $workspace, UserEntity $by, string $title): array
    {
        $course = new CourseEntity($workspace, $by, $title, 'fr');
        $this->em->persist($course);
        // A course opens on a first section: a lesson is added at once.
        $this->em->persist(new CourseSectionEntity($course, 'Section 1', 0));
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * The sheet of a course, and its state.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>
     */
    public function edit(CourseEntity $course, UserEntity $user, array $changes): array
    {
        if (array_key_exists('title', $changes)) {
            $course->entitle(is_string($changes['title']) ? $changes['title'] : '');
        }
        $sheet = ['subtitle', 'description', 'objectives', 'requirements', 'level', 'language'];
        if (array_intersect_key($changes, array_flip($sheet)) !== []) {
            $list = static fn(string $key, array $now): array => array_key_exists($key, $changes)
                ? (is_array($changes[$key]) ? array_values($changes[$key]) : throw new InvalidArgumentException("$key is a list of lines."))
                : $now;
            $text = static fn(string $key, ?string $now): ?string => array_key_exists($key, $changes)
                ? (is_string($changes[$key]) || $changes[$key] === null ? $changes[$key] : throw new InvalidArgumentException("$key is a text."))
                : $now;
            $course->describe(
                $text('subtitle', $course->getSubtitle()),
                $text('description', $course->getDescription()),
                $list('objectives', $course->getObjectives()),
                $list('requirements', $course->getRequirements()),
                (string) $text('level', $course->getLevel()),
                (string) $text('language', $course->getLanguage()),
            );
        }
        if (array_key_exists('progressive', $changes)) {
            $course->unlockProgressively(is_bool($changes['progressive']) ? $changes['progressive'] : throw new InvalidArgumentException('progressive is true or false.'));
        }
        if (array_key_exists('software_id', $changes) || array_key_exists('category_id', $changes)) {
            $workspace = $course->getWorkspace();
            $course->file(
                array_key_exists('software_id', $changes)
                    ? $this->library->filed(SoftwareEntity::class, $changes['software_id'], $workspace)
                    : $course->getSoftware(),
                array_key_exists('category_id', $changes)
                    ? $this->library->filed(CategoryEntity::class, $changes['category_id'], $workspace)
                    : $course->getCategory(),
            );
        }
        $status = $changes['status'] ?? null;
        if ($status !== null) {
            if (!in_array($status, CourseEntity::STATUSES, true)) {
                throw new InvalidArgumentException('The state is draft, published or archived.');
            }
            if ($status === CourseEntity::PUBLISHED) {
                $lessons = $this->lessons($course);
                if ($lessons === []) {
                    throw new InvalidArgumentException('A course is published with one lesson at least.');
                }
                $planned = array_values(array_filter($lessons, static fn(LessonEntity $l): bool => $l->isPlanned()));
                if ($planned !== []) {
                    $names = implode(', ', array_map(static fn(LessonEntity $l): string => '« ' . $l->getTitle() . ' »', array_slice($planned, 0, 3)));
                    $more = count($planned) > 3 ? ' (+' . (count($planned) - 3) . ')' : '';
                    throw new InvalidArgumentException("Des leçons restent à produire avant de publier : {$names}{$more}.");
                }
                foreach ($lessons as $lesson) {
                    if ($lesson->getType() === LessonEntity::WEBINAR) {
                        $agent = $this->webinars->lmsSummary($course->getWorkspace(), $lesson->getWebinarId());
                        if (
                            !$agent || (!in_array($agent['status'], [Webinars::LIVE, Webinars::SCHEDULED], true)
                            && !($agent['status'] === Webinars::ENDED && $agent['has_replay']))
                        ) {
                            throw new InvalidArgumentException('Activez l’agent ou rendez son replay disponible pour « ' . $lesson->getTitle() . ' ».');
                        }
                    }
                    if ($lesson->getType() === LessonEntity::QUIZ && $this->quizzes->questions($this->quizzes->of($lesson)) === []) {
                        throw new InvalidArgumentException('A quiz has no question yet: write its questions before publishing.');
                    }
                    if ($lesson->getType() === LessonEntity::ROLEPLAY && $this->roleplays->of($lesson) === null) {
                        throw new InvalidArgumentException('Une mise en situation orale n’a pas encore de grille configurée : complétez-la avant de publier.');
                    }
                    if ($lesson->getFile() !== null && !$lesson->getFile()->isReady()) {
                        throw new InvalidArgumentException("The video of « {$lesson->getTitle()} » is not ready: wait for it, or replace it.");
                    }
                }
                $course->publish($user);
            } else {
                $course->withdraw($status === CourseEntity::ARCHIVED);
            }
            $this->audit->recordBestEffort(
                "learning.course.$status",
                'success',
                'user',
                (string) $user->getId(),
                'course',
                (string) $course->getId(),
                (string) $course->getWorkspace()->getId(),
                [],
            );
        }
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * A draft made at once as a complete programme (build_course, PR 4): mixes ready
     * tutorials of the library, written texts, links, quizzes, and « à produire » (planned)
     * slots that block publication until filled. Also stays 100% compatible with legacy
     * `tutorials: [id, ...]` sections. Everything is checked before anything is kept.
     *
     * @param array<string,mixed> $sheet subtitle, description, objectives, requirements, level
     * @param list<array{title: string, tutorials?: list<mixed>, lessons?: list<array<string,mixed>>}> $sections
     * @return array<string,mixed>
     */
    public function assemble(WorkspaceEntity $workspace, UserEntity $by, string $title, array $sheet, array $sections): array
    {
        if ($sections === [] || count($sections) > self::SECTIONS_MAX) {
            throw new InvalidArgumentException('A course has from 1 to ' . self::SECTIONS_MAX . ' sections.');
        }
        $totalLessons = 0;
        foreach ($sections as $s) {
            $items = is_array($s['lessons'] ?? null) ? $s['lessons'] : (is_array($s['tutorials'] ?? null) ? $s['tutorials'] : []);
            $totalLessons += count($items);
        }
        if ($totalLessons > self::LESSONS_MAX) {
            throw new InvalidArgumentException('A course has ' . self::LESSONS_MAX . ' lessons at most.');
        }
        $course = new CourseEntity($workspace, $by, $title, 'fr');
        $course->describe(
            is_string($sheet['subtitle'] ?? null) ? $sheet['subtitle'] : null,
            is_string($sheet['description'] ?? null) ? $sheet['description'] : null,
            is_array($sheet['objectives'] ?? null) ? array_values($sheet['objectives']) : [],
            is_array($sheet['requirements'] ?? null) ? array_values($sheet['requirements']) : [],
            is_string($sheet['level'] ?? null) ? $sheet['level'] : $course->getLevel(),
            $course->getLanguage(),
        );
        $made = [$course];
        $quizzesToWrite = [];
        foreach ($sections as $rank => $s) {
            $made[] = $section = new CourseSectionEntity($course, $s['title'], $rank);
            $richLessons = is_array($s['lessons'] ?? null) ? array_values($s['lessons']) : null;
            if ($richLessons !== null) {
                if ($richLessons === []) {
                    throw new InvalidArgumentException("The section « {$s['title']} » has no lesson.");
                }
                foreach ($richLessons as $i => $item) {
                    if (!is_array($item)) {
                        throw new InvalidArgumentException('Each lesson must be an object with a type.');
                    }
                    $type = is_string($item['type'] ?? null) ? $item['type'] : '';
                    $lTitle = is_string($item['title'] ?? null) ? trim($item['title']) : '';
                    if ($type === LessonEntity::TUTORIAL) {
                        $reqId = $item['request_id'] ?? $item['tutorial_id'] ?? null;
                        $request = $this->request($reqId, $workspace);
                        $lesson = new LessonEntity($section, LessonEntity::TUTORIAL, $lTitle !== '' ? $lTitle : $this->tutorialTitle($request), $i);
                        $this->fill($lesson, ['request_id' => $reqId], true);
                        $made[] = $lesson;
                    } elseif ($type === LessonEntity::PLANNED) {
                        $lesson = new LessonEntity($section, LessonEntity::PLANNED, $lTitle, $i);
                        $lesson->plan(is_string($item['brief'] ?? null) ? $item['brief'] : (is_string($item['body'] ?? null) ? $item['body'] : ''));
                        $made[] = $lesson;
                    } elseif ($type === LessonEntity::TEXT) {
                        $lesson = new LessonEntity($section, LessonEntity::TEXT, $lTitle, $i);
                        $this->fill($lesson, ['body' => is_string($item['body'] ?? null) ? $item['body'] : ''], true);
                        $made[] = $lesson;
                    } elseif ($type === LessonEntity::LINK) {
                        $lesson = new LessonEntity($section, LessonEntity::LINK, $lTitle, $i);
                        $linkPayload = ['url' => is_string($item['url'] ?? null) ? $item['url'] : ''];
                        if (is_array($item['chapters'] ?? null)) {
                            $linkPayload['chapters'] = $item['chapters'];
                        }
                        if (is_string($item['body'] ?? null)) {
                            $linkPayload['body'] = $item['body'];
                        }
                        $this->fill($lesson, $linkPayload, true);
                        $made[] = $lesson;
                    } elseif ($type === LessonEntity::QUIZ) {
                        $lesson = new LessonEntity($section, LessonEntity::QUIZ, $lTitle !== '' ? $lTitle : 'Quiz', $i);
                        $made[] = $lesson;
                        $quizzesToWrite[] = [$lesson, is_array($item['quiz'] ?? null) ? $item['quiz'] : $item];
                    } elseif ($type === LessonEntity::WEBINAR) {
                        $wid = is_string($item['webinar_id'] ?? null) ? trim($item['webinar_id']) : '';
                        $wb = $wid !== '' ? $this->webinars->find($workspace, $wid) : null;
                        if ($wb === null) {
                            throw new InvalidArgumentException('Ce webinaire est introuvable dans cette entreprise.');
                        }
                        $lesson = new LessonEntity($section, LessonEntity::WEBINAR, $lTitle !== '' ? $lTitle : mb_substr((string) $wb['title'], 0, LessonEntity::TITLE_MAX), $i);
                        $lesson->attachWebinar($wid);
                        $made[] = $lesson;
                    } else {
                        throw new InvalidArgumentException("Unsupported lesson type in programme: {$type}.");
                    }
                }
            } else {
                $tutorials = is_array($s['tutorials'] ?? null) ? array_values($s['tutorials']) : [];
                if ($tutorials === []) {
                    throw new InvalidArgumentException("The section « {$s['title']} » has no tutorial.");
                }
                foreach ($tutorials as $i => $id) {
                    $request = $this->request($id, $workspace);
                    $made[] = $lesson = new LessonEntity($section, LessonEntity::TUTORIAL, $this->tutorialTitle($request), $i);
                    $this->fill($lesson, ['request_id' => $id], true);
                }
            }
        }
        foreach ($made as $entity) {
            $this->em->persist($entity);
        }
        foreach ($quizzesToWrite as [$quizLesson, $quizInput]) {
            $this->quizzes->write($quizLesson, $quizInput);
        }
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * A copy of a course, a draft, to make another from it: its sheet, its
     * image, its sections and lessons in the same order. The files are shared,
     * not copied: they count once in the storage, and leave when the last
     * lesson that shows them goes.
     *
     * @return array<string,mixed>
     */
    public function duplicate(CourseEntity $course, UserEntity $by): array
    {
        $title = mb_substr($course->getTitle(), 0, CourseEntity::TITLE_MAX - 8) . ' (copie)';
        $copy = new CourseEntity($course->getWorkspace(), $by, $title, $course->getLanguage());
        $copy->describe(
            $course->getSubtitle(),
            $course->getDescription(),
            $course->getObjectives(),
            $course->getRequirements(),
            $course->getLevel(),
            $course->getLanguage(),
        );
        $copy->file($course->getSoftware(), $course->getCategory());
        $copy->unlockProgressively($course->isProgressive());
        $this->em->persist($copy);
        $image = $course->getImageKey();
        if ($image !== null) {
            $key = self::imagePrefix($copy) . bin2hex(random_bytes(8)) . '.jpg';
            $this->store->put($key, $this->store->read($image), 'image/jpeg');
            $copy->illustrate($key);
        }

        $lessons = $this->lessons($course);
        foreach ($this->sections($course) as $section) {
            $sectionCopy = new CourseSectionEntity($copy, $section->getTitle(), $section->getPosition());
            $this->em->persist($sectionCopy);
            foreach ($lessons as $lesson) {
                if (!$lesson->getSection()->getId()->equals($section->getId())) {
                    continue;
                }
                $lessonCopy = new LessonEntity($sectionCopy, $lesson->getType(), $lesson->getTitle(), $lesson->getPosition());
                match (true) {
                    $lesson->getVideo() !== null => $lessonCopy->show($lesson->getVideo()),
                    $lesson->getType() === LessonEntity::TEXT => $lessonCopy->write((string) $lesson->getBody()),
                    $lesson->getType() === LessonEntity::PLANNED => $lessonCopy->plan((string) $lesson->getBody()),
                    $lesson->getType() === LessonEntity::LINK => (static function (LessonEntity $src, LessonEntity $dst): void {
                        $dst->link((string) $src->getUrl());
                        if ($src->getBody() !== null && trim($src->getBody()) !== '') {
                            $dst->annotateLink($src->getBody());
                        }
                    })($lesson, $lessonCopy),
                    $lesson->getFile() !== null => $lessonCopy->attach($lesson->getFile()),
                    $lesson->getType() === LessonEntity::QUIZ => $this->quizzes->copy($lesson, $lessonCopy),
                    $lesson->getType() === LessonEntity::ROLEPLAY => $this->roleplays->copy($lesson, $lessonCopy),
                    $lesson->getType() === LessonEntity::WEBINAR && $lesson->getWebinarId() !== null => $lessonCopy->attachWebinar($lesson->getWebinarId()),
                    default => null,
                };
                $lessonCopy->allowDownload($lesson->isDownloadable());
                $this->em->persist($lessonCopy);
                foreach ($this->em->getRepository(LessonResourceEntity::class)->findBy(['lesson' => $lesson]) as $resource) {
                    $this->em->persist(new LessonResourceEntity($lessonCopy, $resource->getFile()));
                }
            }
        }
        $this->em->flush();

        return $this->view($copy);
    }

    /** Draft or archived courses may be deleted; a published course must be unpublished or archived first. */
    public function remove(CourseEntity $course): void
    {
        if ($course->getStatus() === CourseEntity::PUBLISHED) {
            throw new InvalidArgumentException('A published course must be unpublished or archived before it is deleted.');
        }
        $files = $this->filesOf($this->lessons($course));
        $image = $course->getImageKey() !== null ? self::imagePrefix($course) : null;
        $this->pathEnrollments->removeIfUnused($course, null, function () use ($course): void {
            $this->em->remove($course);
            $this->em->flush();
        });
        if ($image !== null) {
            $this->store->deletePrefix($image);
        }
        // Its sections and lessons left with it in the database: nothing of them is kept in memory.
        $this->em->clear();
        $this->sweep($files);
    }

    /**
     * The image of the course: a PNG or a JPEG of 5 MB at most, drawn again as a JPEG of 1280 x 720 at most.
     * Null takes it away.
     *
     * @return array<string,mixed>
     */
    public function illustrate(CourseEntity $course, ?string $bytes): array
    {
        $jpeg = null;
        if ($bytes !== null) {
            if ($bytes === '' || strlen($bytes) > self::IMAGE_MAX_BYTES) {
                throw new InvalidArgumentException('The image is 5 MB at most.');
            }
            $type = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
            $source = in_array($type, ['image/png', 'image/jpeg'], true) ? @imagecreatefromstring($bytes) : false;
            if ($source === false) {
                throw new InvalidArgumentException('The image is a PNG or a JPEG.');
            }
            [$w, $h] = [imagesx($source), imagesy($source)];
            $scale = min(1, self::IMAGE_WIDTH / $w, self::IMAGE_HEIGHT / $h);
            [$nw, $nh] = [max(1, (int) round($w * $scale)), max(1, (int) round($h * $scale))];
            $image = imagecreatetruecolor($nw, $nh);
            // A transparent PNG on white, not on black.
            imagefill($image, 0, 0, (int) imagecolorallocate($image, 255, 255, 255));
            imagecopyresampled($image, $source, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start();
            imagejpeg($image, null, 85);
            $jpeg = (string) ob_get_clean();
        }
        if ($course->getImageKey() !== null) {
            $this->store->deletePrefix(self::imagePrefix($course));
        }
        $key = null;
        if ($jpeg !== null) {
            $key = self::imagePrefix($course) . bin2hex(random_bytes(8)) . '.jpg';
            $this->store->put($key, $jpeg, 'image/jpeg');
        }
        $course->illustrate($key);
        $this->em->flush();

        return $this->view($course);
    }

    /** @return array<string,mixed> */
    public function addSection(CourseEntity $course, string $title): array
    {
        $sections = $this->sections($course);
        if (count($sections) >= self::SECTIONS_MAX) {
            throw new InvalidArgumentException('A course has ' . self::SECTIONS_MAX . ' sections at most.');
        }
        $this->em->persist(new CourseSectionEntity($course, $title, count($sections)));
        $course->touch();
        $this->em->flush();

        return $this->view($course);
    }

    /** @return array<string,mixed> */
    public function renameSection(CourseSectionEntity $section, string $title): array
    {
        $section->entitle($title);
        $section->getCourse()->touch();
        $this->em->flush();

        return $this->view($section->getCourse());
    }

    /**
     * Its lessons go with it.
     *
     * @return array<string,mixed>
     */
    public function removeSection(CourseSectionEntity $section): array
    {
        $course = $section->getCourse();
        $lessons = array_values(array_filter(
            $this->lessons($course),
            static fn(LessonEntity $l): bool => $l->getSection()->getId()->equals($section->getId()),
        ));
        $files = $this->filesOf($lessons);
        $ids = array_map(static fn(LessonEntity $l): string => (string) $l->getId(), $lessons);
        $this->pathEnrollments->removeIfUnused($course, $ids, function () use ($section, $course): void {
            $this->em->remove($section);
            $course->touch();
            $this->em->flush();
        });
        $this->sweep($files);
        $this->em->clear();
        $course = $this->em->find(CourseEntity::class, $course->getId()) ?? throw new InvalidArgumentException('The course is gone.');
        // The ranks stay 0, 1, 2…
        foreach ($this->sections($course) as $rank => $left) {
            $left->place($rank);
        }
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * A lesson at the end of a section.
     *
     * @param array<string,mixed> $input type, title, and request_id, body or url by type
     * @return array<string,mixed>
     */
    public function addLesson(CourseSectionEntity $section, array $input): array
    {
        $course = $section->getCourse();
        if (count($this->lessons($course)) >= self::LESSONS_MAX) {
            throw new InvalidArgumentException('A course has ' . self::LESSONS_MAX . ' lessons at most.');
        }
        $type = is_string($input['type'] ?? null) ? $input['type'] : '';
        $title = is_string($input['title'] ?? null) ? trim($input['title']) : '';
        // A tutorial or simulation lesson takes the title of its tutorial when none is given.
        if ($title === '' && in_array($type, [LessonEntity::TUTORIAL, LessonEntity::SIMULATION], true)) {
            if ($type === LessonEntity::SIMULATION && is_string($input['asset_id'] ?? null) && trim($input['asset_id']) !== '') {
                try {
                    $asset = $this->em->find(MediaAssetEntity::class, new Id(trim($input['asset_id'])));
                    if ($asset !== null && $asset->getWorkspace()->getId()->equals($course->getWorkspace()->getId())) {
                        $title = $this->tutorialTitle($asset->getTrainingRequest());
                    }
                } catch (InvalidArgumentException) {
                    // Fall through to request_id lookup below.
                }
            }
            if ($title === '') {
                $title = $this->tutorialTitle($this->request($input['request_id'] ?? null, $course->getWorkspace()));
            }
        }
        if ($title === '' && $type === LessonEntity::QUIZ) {
            $title = 'Quiz';
        }
        if ($title === '' && $type === LessonEntity::WEBINAR) {
            $wid = is_string($input['webinar_id'] ?? null) ? trim($input['webinar_id']) : '';
            $wb = $wid !== '' ? $this->webinars->find($course->getWorkspace(), $wid) : null;
            $title = $wb === null ? '' : mb_substr((string) $wb['title'], 0, LessonEntity::TITLE_MAX);
        }
        // A lesson made of a file takes its name, without the extension.
        if ($title === '' && in_array($type, LessonEntity::WITH_FILE, true)) {
            $named = $this->files->find($input['file_id'] ?? null, $course->getWorkspace());
            $title = $named === null ? '' : mb_substr(pathinfo($named->getName(), PATHINFO_FILENAME), 0, LessonEntity::TITLE_MAX);
        }
        $rank = count(array_filter($this->lessons($course), static fn(LessonEntity $l): bool => $l->getSection()->getId()->equals($section->getId())));
        $lesson = new LessonEntity($section, $type, $title, $rank);
        $this->fill($lesson, $input + match ($type) {
            LessonEntity::TEXT => ['body' => ''],
            LessonEntity::PLANNED => ['brief' => ''],
            default => [],
        }, true);
        $this->em->persist($lesson);
        $course->touch();
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * @param array<string,mixed> $changes title, optional `type` (to fulfill a `planned` lesson), and request_id, body/brief, url or quiz by type
     * @return array<string,mixed>
     */
    public function editLesson(LessonEntity $lesson, array $changes): array
    {
        if (array_key_exists('title', $changes)) {
            $lesson->entitle(is_string($changes['title']) ? $changes['title'] : '');
        }
        $former = $lesson->getFile();
        $converting = false;
        if ($lesson->isPlanned() && is_string($changes['type'] ?? null) && $changes['type'] !== '' && $changes['type'] !== LessonEntity::PLANNED) {
            $lesson->fulfillAs($changes['type']);
            $converting = true;
        }
        $this->fill($lesson, $changes + ($converting && $lesson->getType() === LessonEntity::TEXT && !array_key_exists('body', $changes) ? ['body' => ''] : []), $converting);
        $course = $lesson->getSection()->getCourse();
        $course->touch();
        $this->em->flush();
        // A file replaced by another leaves with its place in the storage.
        if ($former !== null && !$former->getId()->equals($lesson->getFile()?->getId() ?? $former->getId())) {
            $this->sweep([$former]);
        }

        return $this->view($course);
    }

    /** @return array<string,mixed> */
    public function removeLesson(LessonEntity $lesson): array
    {
        $course = $lesson->getSection()->getCourse();
        $section = $lesson->getSection();
        $files = $this->filesOf([$lesson]);
        $this->pathEnrollments->removeIfUnused($course, [(string) $lesson->getId()], function () use ($lesson, $course): void {
            $this->em->remove($lesson);
            $course->touch();
            $this->em->flush();
        });
        $this->sweep($files);
        $rank = 0;
        foreach ($this->lessons($course) as $left) {
            if ($left->getSection()->getId()->equals($section->getId()) && !$left->getId()->equals($lesson->getId())) {
                $left->place($section, $rank++);
            }
        }
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * A file to take away, joined to a lesson.
     *
     * @return array<string,mixed>
     */
    public function addResource(LessonEntity $lesson, mixed $fileId): array
    {
        $file = $this->files->find($fileId, $lesson->getWorkspace());
        if ($file === null || !$file->isReady() || $file->getKind() !== CourseFileEntity::ATTACHMENT) {
            throw new InvalidArgumentException('This file is not an attachment sent in full.');
        }
        if (count($this->em->getRepository(LessonResourceEntity::class)->findBy(['lesson' => $lesson])) >= self::RESOURCES_MAX) {
            throw new InvalidArgumentException('A lesson has ' . self::RESOURCES_MAX . ' attachments at most.');
        }
        if ($this->files->isUsed($file)) {
            throw new InvalidArgumentException('This file is already joined to a lesson.');
        }
        $this->em->persist(new LessonResourceEntity($lesson, $file));
        $course = $lesson->getSection()->getCourse();
        $course->touch();
        $this->em->flush();

        return $this->view($course);
    }

    /** @return array<string,mixed> */
    public function removeResource(LessonResourceEntity $resource): array
    {
        $course = $resource->getLesson()->getSection()->getCourse();
        $file = $resource->getFile();
        $this->em->remove($resource);
        $course->touch();
        $this->em->flush();
        $this->sweep([$file]);

        return $this->view($course);
    }

    /** A resource of this lesson by its id. */
    public function resource(mixed $id, LessonEntity $lesson): ?LessonResourceEntity
    {
        $found = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->em->find(LessonResourceEntity::class, new Id($id)) : null;

        return $found !== null && $found->getLesson()->getId()->equals($lesson->getId()) ? $found : null;
    }

    /**
     * The files the lessons show or carry: what is to sweep once they are gone.
     *
     * @param iterable<LessonEntity> $lessons
     * @return list<CourseFileEntity>
     */
    private function filesOf(iterable $lessons): array
    {
        $files = [];
        foreach ($lessons as $lesson) {
            if ($lesson->getFile() !== null) {
                $files[] = $lesson->getFile();
            }
            foreach ($this->em->getRepository(LessonResourceEntity::class)->findBy(['lesson' => $lesson]) as $resource) {
                $files[] = $resource->getFile();
            }
        }

        return $files;
    }

    /**
     * The files nothing shows any more leave the bucket and the count of the company.
     *
     * @param list<CourseFileEntity> $files
     */
    private function sweep(array $files): void
    {
        foreach ($files as $file) {
            $kept = $this->em->find(CourseFileEntity::class, $file->getId());
            if ($kept !== null && !$this->files->isUsed($kept)) {
                $this->files->remove($kept);
            }
        }
    }

    private static function imagePrefix(CourseEntity $course): string
    {
        return "media/{$course->getWorkspace()->getId()}/course-images/{$course->getId()}/";
    }

    /**
     * The whole order of a programme, as the page shows it after a drag: every
     * section of the course once, every lesson once. Anything else is refused,
     * so a stale page cannot lose a lesson.
     *
     * @param array<mixed> $order [{id, lessons: [id, …]}, …]
     * @return array<string,mixed>
     */
    public function arrange(CourseEntity $course, array $order): array
    {
        $sections = [];
        foreach ($this->sections($course) as $section) {
            $sections[(string) $section->getId()] = $section;
        }
        $lessons = [];
        foreach ($this->lessons($course) as $lesson) {
            $lessons[(string) $lesson->getId()] = $lesson;
        }

        $seenSections = [];
        $seenLessons = [];
        foreach (array_values($order) as $rank => $entry) {
            $id = is_array($entry) && is_string($entry['id'] ?? null) ? $entry['id'] : '';
            $section = $sections[$id] ?? throw new InvalidArgumentException('The programme names a section this course does not have.');
            if (isset($seenSections[$id])) {
                throw new InvalidArgumentException('A section is named once.');
            }
            $seenSections[$id] = true;
            $section->place($rank);
            foreach (array_values(is_array($entry['lessons'] ?? null) ? $entry['lessons'] : []) as $place => $lessonId) {
                $lesson = $lessons[is_string($lessonId) ? $lessonId : ''] ?? throw new InvalidArgumentException('The programme names a lesson this course does not have.');
                if (isset($seenLessons[$lessonId])) {
                    throw new InvalidArgumentException('A lesson is named once.');
                }
                $seenLessons[$lessonId] = true;
                $lesson->place($section, $place);
            }
        }
        if (count($seenSections) !== count($sections) || count($seenLessons) !== count($lessons)) {
            throw new InvalidArgumentException('The programme changed since this page read it: read it again.');
        }
        $course->touch();
        $this->em->flush();

        return $this->view($course);
    }

    /**
     * A course, a section, a lesson, a path or an assignment of this company by its id.
     *
     * @template T of CourseEntity|CourseSectionEntity|LessonEntity|LearningPathEntity|AssignmentEntity
     * @param class-string<T> $class
     * @return T|null
     */
    public function find(string $class, mixed $id, WorkspaceEntity $workspace): ?object
    {
        $found = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->em->find($class, new Id($id)) : null;

        return $found !== null && $found->getWorkspace()->getId()->equals($workspace->getId()) ? $found : null;
    }

    /**
     * The course with its whole programme, for the builder.
     *
     * @return array<string,mixed>
     */
    public function view(CourseEntity $course): array
    {
        $lessons = $this->lessons($course);
        $latest = $this->latestVideos($lessons);

        return $this->summary($course, $this->lessonMetrics($lessons)) + [
            'subtitle' => $course->getSubtitle(),
            'description' => $course->getDescription(),
            'objectives' => $course->getObjectives(),
            'requirements' => $course->getRequirements(),
            'level' => $course->getLevel(),
            'language' => $course->getLanguage(),
            'progressive' => $course->isProgressive(),
            'roleplay_entitlements' => [
                'entitled_roleplay' => $this->roleplays->canUseRoleplay($course->getWorkspace()),
                'entitled_custom_compliance' => $this->roleplays->canUseCustomCompliance($course->getWorkspace()),
            ],
            'sections' => array_map(fn(CourseSectionEntity $s): array => [
                'id' => (string) $s->getId(),
                'title' => $s->getTitle(),
                'lessons' => array_values(array_map(
                    fn(LessonEntity $l): array => $this->lessonView($l, $latest),
                    array_filter($lessons, static fn(LessonEntity $l): bool => $l->getSection()->getId()->equals($s->getId())),
                )),
            ], $this->sections($course)),
        ];
    }

    /** @return list<CourseSectionEntity> */
    public function sectionsOf(CourseEntity $course): array
    {
        return $this->sections($course);
    }

    /** @return list<CourseSectionEntity> */
    private function sections(CourseEntity $course): array
    {
        return $this->em->getRepository(CourseSectionEntity::class)->findBy(['course' => $course], ['position' => 'ASC', 'id.value' => 'ASC']);
    }

    /**
     * The lessons of a course in the order of its programme.
     *
     * @return list<LessonEntity>
     */
    public function lessons(CourseEntity $course): array
    {
        $sections = $this->sections($course);
        if ($sections === []) {
            return [];
        }
        $lessons = $this->em->getRepository(LessonEntity::class)->findBy(['section' => $sections], ['position' => 'ASC', 'id.value' => 'ASC']);
        $rank = [];
        foreach ($sections as $i => $section) {
            $rank[(string) $section->getId()] = $i;
        }
        usort($lessons, static fn(LessonEntity $a, LessonEntity $b): int => [$rank[(string) $a->getSection()->getId()], $a->getPosition()]
            <=> [$rank[(string) $b->getSection()->getId()], $b->getPosition()]);

        return $lessons;
    }

    /**
     * What a lesson shows, by its kind.
     *
     * @param array<string,mixed> $input
     */
    private function fill(LessonEntity $lesson, array $input, bool $new): void
    {
        $given = static fn(string $key): bool => array_key_exists($key, $input);
        switch ($lesson->getType()) {
            case LessonEntity::TUTORIAL:
                if ($new || $given('request_id')) {
                    $request = $this->request($input['request_id'] ?? null, $lesson->getWorkspace());
                    $lesson->show($this->library->latest($request) ?? throw new InvalidArgumentException('This tutorial has no video ready.'));
                }
                break;
            case LessonEntity::SIMULATION:
                if ($new || $given('request_id') || $given('asset_id')) {
                    $asset = null;
                    if (is_string($input['asset_id'] ?? null) && trim($input['asset_id']) !== '') {
                        try {
                            $candidate = $this->em->find(MediaAssetEntity::class, new Id(trim($input['asset_id'])));
                            if ($candidate !== null && $candidate->getWorkspace()->getId()->equals($lesson->getWorkspace()->getId())) {
                                $asset = $candidate;
                            }
                        } catch (InvalidArgumentException) {
                            $asset = null;
                        }
                    }
                    if ($asset === null) {
                        $request = $this->request($input['request_id'] ?? null, $lesson->getWorkspace());
                        $asset = $this->library->latest($request);
                    }
                    if ($asset === null) {
                        throw new InvalidArgumentException('Ce tutoriel n’a pas encore d’enregistrement prêt pour une simulation.');
                    }
                    $pass = isset($input['pass_percent']) && is_numeric($input['pass_percent'])
                        ? (int) $input['pass_percent']
                        : $lesson->getSimulationPassPercent();
                    $lesson->showSimulation($asset, $pass);
                } elseif ($given('pass_percent') && is_numeric($input['pass_percent'])) {
                    $lesson->setSimulationPassPercent((int) $input['pass_percent']);
                }
                break;
            case LessonEntity::TEXT:
                if ($given('body')) {
                    $lesson->write(is_string($input['body']) ? $input['body'] : throw new InvalidArgumentException('body is a text.'));
                }
                break;
            case LessonEntity::PLANNED:
                if ($given('brief') || $given('body')) {
                    $raw = $given('brief') ? $input['brief'] : $input['body'];
                    $lesson->plan(is_string($raw) ? $raw : throw new InvalidArgumentException('brief is a text.'));
                }
                break;
            case LessonEntity::LINK:
                if ($new || $given('url')) {
                    $lesson->link(is_string($input['url'] ?? null) ? $input['url'] : '');
                }
                if ($given('chapters') || $given('body')) {
                    $notes = is_string($input['body'] ?? null) ? $input['body'] : '';
                    if ($given('chapters') && is_array($input['chapters'])) {
                        $lesson->annotateLink(self::formatLinkChaptersBody($input['chapters'], $notes));
                    } else {
                        $lesson->annotateLink($notes);
                    }
                }
                break;
            case LessonEntity::QUIZ:
                if ($new || $given('quiz')) {
                    $this->quizzes->write($lesson, is_array($input['quiz'] ?? null) ? $input['quiz'] : []);
                }
                break;
            case LessonEntity::ROLEPLAY:
                if ($new || $given('roleplay')) {
                    $this->roleplays->write($lesson, is_array($input['roleplay'] ?? null) ? $input['roleplay'] : []);
                }
                break;
            case LessonEntity::WEBINAR:
                if ($new || $given('webinar_id')) {
                    $wid = is_string($input['webinar_id'] ?? null) ? trim($input['webinar_id']) : '';
                    if ($wid === '' || $this->webinars->find($lesson->getWorkspace(), $wid) === null) {
                        throw new InvalidArgumentException('Ce webinaire est introuvable dans cette entreprise.');
                    }
                    $lesson->attachWebinar($wid);
                }
                break;
            case LessonEntity::VIDEO:
            case LessonEntity::AUDIO:
            case LessonEntity::DOCUMENT:
                if ($new || $given('file_id')) {
                    $file = $this->files->find($input['file_id'] ?? null, $lesson->getWorkspace())
                        ?? throw new InvalidArgumentException('This file does not exist.');
                    // One file, one lesson: deleting a lesson never takes the file of another.
                    $same = $lesson->getFile() !== null && $lesson->getFile()->getId()->equals($file->getId());
                    if (!$same && $this->files->isUsed($file)) {
                        throw new InvalidArgumentException('This file is already in a lesson.');
                    }
                    $lesson->attach($file);
                }
                if ($given('downloadable')) {
                    if (!is_bool($input['downloadable'])) {
                        throw new InvalidArgumentException('downloadable is true or false.');
                    }
                    $lesson->allowDownload($input['downloadable']);
                }
                break;
        }
    }

    /** A tutorial of this company by the id of its request. */
    private function request(mixed $id, WorkspaceEntity $workspace): TrainingRequestEntity
    {
        $found = is_string($id) && preg_match('/^[0-9a-f-]{36}$/i', $id) === 1 ? $this->em->find(TrainingRequestEntity::class, new Id($id)) : null;
        if (!$found instanceof TrainingRequestEntity || !$found->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new InvalidArgumentException('This tutorial does not exist.');
        }

        return $found;
    }

    /** The title a creator gave the tutorial in the library, else the one it was made with. */
    private function tutorialTitle(TrainingRequestEntity $request): string
    {
        $filed = $this->em->getRepository(TutorialEntity::class)->findOneBy(['trainingRequest' => $request]);
        if ($filed instanceof TutorialEntity) {
            return $filed->getTitle();
        }
        $video = $this->library->latest($request) ?? throw new InvalidArgumentException('This tutorial has no video ready.');

        return mb_substr($this->library->titleOf($video), 0, LessonEntity::TITLE_MAX);
    }

    /**
     * The latest ready video of each tutorial the lessons show, by the id of its request.
     *
     * @param list<LessonEntity> $lessons
     * @return array<string,string>
     */
    private function latestVideos(array $lessons): array
    {
        $latest = [];
        foreach ($lessons as $lesson) {
            $request = $lesson->getVideo()?->getTrainingRequest();
            if ($request !== null && !isset($latest[(string) $request->getId()])) {
                $latest[(string) $request->getId()] = (string) $this->library->latest($request)?->getId();
            }
        }

        return $latest;
    }

    /**
     * @param list<LessonEntity> $lessons
     * @return array{lessons:int,planned:int,duration:int,poster:?string}
     */
    private function lessonMetrics(array $lessons): array
    {
        $duration = 0;
        $poster = null;
        foreach ($lessons as $lesson) {
            $sent = $lesson->getFile();
            $duration += (int) $sent?->getDurationMs();
            $sentPoster = $sent?->getOutput()['poster'] ?? null;
            if ($sent !== null && $sent->isReady() && $sent->getKind() === CourseFileEntity::VIDEO && is_string($sentPoster)) {
                $poster ??= $sent->prefix() . 'hls/' . $sentPoster;
            }
            $video = $lesson->getVideo();
            if ($video === null) {
                continue;
            }
            $duration += $video->getDurationMs();
            // Without an image of its own, the image of its first tutorial.
            $name = $video->getOutput()['poster'] ?? null;
            $poster ??= is_string($name) ? $video->prefix() . 'hls/' . $name : null;
        }

        return ['lessons' => count($lessons), 'planned' => count(array_filter(
            $lessons,
            static fn(LessonEntity $l): bool => $l->isPlanned()
        )), 'duration' => $duration, 'poster' => $poster];
    }

    /** @param array{lessons?:int,planned?:int,duration?:int,poster?:?string} $metrics */
    private function summary(CourseEntity $course, array $metrics): array
    {
        $software = $course->getSoftware();
        $category = $course->getCategory();
        $image = $course->getImageKey();
        $posterKey = $image ?? $metrics['poster'] ?? null;

        return [
            'id' => (string) $course->getId(),
            'title' => $course->getTitle(),
            'subtitle' => $course->getSubtitle(),
            'level' => $course->getLevel(),
            'status' => $course->getStatus(),
            'freshness' => $course->freshness(),
            'governance' => $course->governance(),
            'software' => $software === null ? null : ['id' => (string) $software->getId(), 'name' => $software->getName(), 'kind' => $software->getKind()->value],
            'category' => $category === null ? null : [
                'id' => (string) $category->getId(),
                'name' => $category->getName(),
                'parent_id' => $category->getParent() === null ? null : (string) $category->getParent()->getId(),
            ],
            'lessons_count' => $metrics['lessons'] ?? 0,
            'planned_count' => $metrics['planned'] ?? 0,
            'duration_ms' => $metrics['duration'] ?? 0,
            'poster_url' => $posterKey === null ? null : $this->store->getUrl($posterKey, MediaPlayback::LINK_SECONDS),
            'has_image' => $image !== null,
            'published_at' => $course->getPublishedAt()?->getTimestamp(),
            'updated_at' => $course->getUpdatedAt()->getTimestamp(),
        ];
    }

    /**
     * @param array<string,string> $latest
     * @return array<string,mixed>
     */
    private function lessonView(LessonEntity $lesson, array $latest): array
    {
        $resources = $this->em->getRepository(LessonResourceEntity::class)->findBy(['lesson' => $lesson], ['createdAt' => 'ASC', 'id.value' => 'ASC']);
        $view = [
            'id' => (string) $lesson->getId(),
            'type' => $lesson->getType(),
            'title' => $lesson->getTitle(),
            'duration_ms' => null,
            'resources' => array_map(
                fn(LessonResourceEntity $r): array => ['id' => (string) $r->getId(), 'file' => $this->files->view($r->getFile())],
                $resources,
            ),
        ];
        $file = $lesson->getFile();
        $video = $lesson->getVideo();

        return array_merge($view, match ($lesson->getType()) {
            LessonEntity::TUTORIAL => $video === null ? [] : [
                'request_id' => (string) $video->getTrainingRequest()->getId(),
                'video_id' => (string) $video->getId(),
                'duration_ms' => $video->getDurationMs(),
                // Filmed again since it was chosen: the lesson still shows the former video.
                'newer_video' => ($latest[(string) $video->getTrainingRequest()->getId()] ?? '') !== (string) $video->getId(),
            ],
            LessonEntity::TEXT => ['body' => (string) $lesson->getBody()],
            LessonEntity::PLANNED => ['brief' => (string) ($lesson->getBody() ?? ''), 'planned' => true],
            // Its rules only: the questions and their answers are read by the editor alone (Quizzes::view).
            LessonEntity::QUIZ => ['quiz' => $this->quizzes->rules($this->quizzes->of($lesson))],
            LessonEntity::ROLEPLAY => ['roleplay' => $this->roleplays->summary($lesson)],
            LessonEntity::LINK => [
                'url' => (string) $lesson->getUrl(),
                'embed' => self::embed((string) $lesson->getUrl()),
                'body' => (string) ($lesson->getBody() ?? ''),
                'chapters' => self::parseLinkChapters($lesson->getBody()),
            ],
            LessonEntity::AUDIO, LessonEntity::DOCUMENT => $file === null ? [] : [
                'file' => $this->files->view($file),
                'duration_ms' => $file->getDurationMs(),
                'downloadable' => $lesson->isDownloadable(),
            ],
            LessonEntity::VIDEO => $file === null ? [] : [
                'file' => $this->files->view($file),
                'duration_ms' => $file->getDurationMs(),
                'poster_url' => $this->videos->posterUrl($file),
            ],
            LessonEntity::WEBINAR => [
                'webinar_id' => $lesson->getWebinarId(),
                'webinar' => $this->webinars->lmsSummary($lesson->getWorkspace(), $lesson->getWebinarId()),
            ],
            LessonEntity::SIMULATION => [
                'request_id' => $video === null ? null : (string) $video->getTrainingRequest()->getId(),
                'video_id' => $video === null ? null : (string) $video->getId(),
                'pass_percent' => $lesson->getSimulationPassPercent(),
                'step_count' => is_array($video?->getSimulationManifest()['steps'] ?? null)
                    ? count($video->getSimulationManifest()['steps'])
                    : 0,
            ],
            default => [],
        });
    }

    /**
     * How a link is shown: the player of YouTube or Vimeo by the id read in
     * its address, never an address taken as given; a page for the rest.
     *
     * @return array{kind:string,url:?string}
     */
    public static function embed(string $url): array
    {
        $host = strtolower((string) preg_replace('/^(www|m)\./', '', (string) parse_url($url, PHP_URL_HOST)));
        $path = (string) parse_url($url, PHP_URL_PATH);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $youtube = match (true) {
            $host === 'youtu.be' => ltrim($path, '/'),
            $host === 'youtube.com' && $path === '/watch' => is_string($query['v'] ?? null) ? $query['v'] : '',
            $host === 'youtube.com' && preg_match('#^/(embed|shorts|live)/([^/]+)#', $path, $m) === 1 => $m[2],
            default => '',
        };
        if (preg_match('/^[A-Za-z0-9_-]{6,20}$/', $youtube) === 1) {
            return ['kind' => 'youtube', 'url' => "https://www.youtube-nocookie.com/embed/$youtube"];
        }
        if (in_array($host, ['vimeo.com', 'player.vimeo.com'], true) && preg_match('#/(\d{5,12})(/|$)#', $path, $m) === 1) {
            return ['kind' => 'vimeo', 'url' => "https://player.vimeo.com/video/{$m[1]}"];
        }
        if ($host === 'loom.com' && preg_match('#^/(share|embed)/([A-Za-z0-9]{16,48})#', $path, $m) === 1) {
            return ['kind' => 'loom', 'url' => "https://www.loom.com/embed/{$m[2]}"];
        }

        return ['kind' => 'page', 'url' => null];
    }

    /**
     * Parses timestamped chapters from a `link` lesson's Markdown body:
     * supports `[00:00] Titre — description`, `- [02:15] Titre`, `02:15 - Titre`, `1:05:10 Titre`.
     *
     * @return list<array{start_s: int, label: string, title: string, description: string}>
     */
    public static function parseLinkChapters(?string $body): array
    {
        if ($body === null || trim($body) === '') {
            return [];
        }

        $lines = preg_split('/\R/u', $body) ?: [];
        $chapters = [];
        $seen = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }
            if (preg_match('/^(?:[-•*]\s*)?`?[\[(]?(\d{1,2}:\d{2}(?::\d{2})?)[\])]?`?\s*(?:[-–—:|]\s*)?(.+)$/u', $trimmed, $m) !== 1) {
                continue;
            }
            $parts = array_map('intval', explode(':', $m[1]));
            $seconds = match (count($parts)) {
                2 => ($parts[1] < 60) ? ($parts[0] * 60 + $parts[1]) : null,
                3 => ($parts[1] < 60 && $parts[2] < 60) ? ($parts[0] * 3600 + $parts[1] * 60 + $parts[2]) : null,
                default => null,
            };
            if ($seconds === null || isset($seen[$seconds])) {
                continue;
            }
            $rest = trim($m[2]);
            if ($rest === '') {
                continue;
            }
            $title = $rest;
            $description = '';
            if (preg_match('/^(.+?)\s+[—–-]\s+(.+)$/u', $rest, $split) === 1) {
                $title = trim($split[1]);
                $description = trim($split[2]);
            }
            $title = trim(preg_replace('/\*\*([^*]+)\*\*/', '$1', $title) ?: $title);
            if ($title === '') {
                continue;
            }
            $seen[$seconds] = true;
            $h = intdiv($seconds, 3600);
            $min = intdiv($seconds % 3600, 60);
            $sec = $seconds % 60;
            $chapters[] = [
                'start_s' => $seconds,
                'label' => $h > 0 ? sprintf('%d:%02d:%02d', $h, $min, $sec) : sprintf('%02d:%02d', $min, $sec),
                'title' => mb_substr($title, 0, 140),
                'description' => mb_substr($description, 0, 400),
            ];
        }

        usort($chapters, static fn(array $a, array $b): int => $a['start_s'] <=> $b['start_s']);

        return array_slice($chapters, 0, 40);
    }

    /**
     * Formats structured chapter items + optional Markdown notes into clean `LessonEntity::LINK` body text.
     *
     * @param array<int,mixed> $chapters
     */
    public static function formatLinkChaptersBody(array $chapters, string $notes = ''): string
    {
        $lines = [];
        foreach ($chapters as $ch) {
            if (!is_array($ch)) {
                continue;
            }
            $title = trim((string) ($ch['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $startS = null;
            if (isset($ch['start_s']) && is_numeric($ch['start_s'])) {
                $startS = max(0, (int) $ch['start_s']);
            } elseif (isset($ch['time']) && is_string($ch['time']) && preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($ch['time']), $m) === 1) {
                $startS = isset($m[3]) && $m[3] !== ''
                    ? ((int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3])
                    : ((int) $m[1] * 60 + (int) $m[2]);
            }
            if ($startS === null) {
                continue;
            }
            $h = intdiv($startS, 3600);
            $min = intdiv($startS % 3600, 60);
            $sec = $startS % 60;
            $clock = $h > 0 ? sprintf('%d:%02d:%02d', $h, $min, $sec) : sprintf('%02d:%02d', $min, $sec);
            $desc = trim((string) ($ch['description'] ?? ''));
            $lines[] = $desc !== '' ? "- [{$clock}] **{$title}** — {$desc}" : "- [{$clock}] **{$title}**";
        }

        $parts = [];
        if ($lines !== []) {
            $parts[] = "### Chapitres\n" . implode("\n", $lines);
        }
        if (trim($notes) !== '') {
            $parts[] = trim($notes);
        }

        return implode("\n\n", $parts);
    }
}
