<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Conversation\Application\ConfirmedWhen;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Manages lessons & sections of an existing course (PR 4): fills « à produire » (`planned`)
 * slots in place as videos, texts, links or quizzes are produced, adds/removes lessons or
 * sections, or updates draft metadata.
 *
 * Runs without a click on a draft course; asks for confirmation via `ConfirmedWhen` when the
 * course is already published (since changes are immediately visible to learners).
 */
final class ManageCourseLessonsTool extends TrainingTool implements ConfirmedWhen
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Courses $courses,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'manage_course_lessons';
    }

    public function needsConfirmation(ConversationEntity $conversation, array $input): bool
    {
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $conversation->getWorkspace());

        return $course !== null && $course->getStatus() === CourseEntity::PUBLISHED;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Complète ou ajuste le programme d'une formation existante : "
                . "remplit une leçon « à produire » (`fill_lesson` en passant son `lesson_id` + le type final `tutorial`/`webinar`/`text`/`link`/`quiz` et son contenu), "
                . "ajoute une leçon (`add_lesson`), ajoute une section (`add_section`), supprime une leçon (`remove_lesson`) ou met à jour la fiche (`edit_course`). "
                . "Sur un brouillon, l'action s'exécute immédiatement sans carte de confirmation ; sur une formation déjà publiée, la plateforme demande le clic du créateur. "
                . "Lis d'abord les identifiants avec `read_course` si tu ne les as pas encore.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation."],
                'action' => ['type' => 'string', 'enum' => ['fill_lesson', 'add_lesson', 'add_section', 'remove_lesson', 'edit_course']],
                'section_id' => ['type' => 'string', 'description' => 'Requis pour `add_lesson` : identifiant de la section cible.'],
                'lesson_id' => ['type' => 'string', 'description' => 'Requis pour `fill_lesson` et `remove_lesson` : identifiant de la leçon.'],
                'type' => ['type' => 'string', 'enum' => ['tutorial', 'webinar', 'text', 'link', 'quiz', 'planned'], 'description' => 'Type final de la leçon (pour `fill_lesson` ou `add_lesson`).'],
                'title' => ['type' => 'string', 'description' => 'Titre de la leçon, de la section ou de la formation.'],
                'request_id' => ['type' => 'string', 'description' => 'Pour type=tutorial : identifiant du tuto ou de la vidéo 2D prête (de `find_tutorials` ou `get_job_status`).'],
                'webinar_id' => ['type' => 'string', 'description' => 'Pour type=webinar : identifiant d’un Agent Live (Onboarding ou Webinaire, de `find_tutorials.webinars`).'],
                'body' => ['type' => 'string', 'description' => 'Pour type=text : contenu Markdown de la leçon. Pour type=link : notes ou chapitres horodatés optionnels.'],
                'brief' => ['type' => 'string', 'description' => 'Pour type=planned : brief de ce qu\'il reste à produire.'],
                'url' => ['type' => 'string', 'description' => 'Pour type=link : adresse HTTPS (YouTube, Vimeo, Loom ou page web).'],
                'chapters' => [
                    'type' => 'array',
                    'description' => 'Pour type=link (vidéo YouTube/Vimeo/Loom chapitrée) : liste de `{start_s|time, title, description?}`.',
                    'items' => ['type' => 'object'],
                ],
                'quiz' => ['type' => 'object', 'description' => 'Pour type=quiz : règles et questions du quiz.'],
                'subtitle' => ['type' => 'string', 'description' => 'Pour `edit_course`.'],
                'description' => ['type' => 'string', 'description' => 'Pour `edit_course`.'],
                'objectives' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Pour `edit_course`.'],
                'requirements' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Pour `edit_course`.'],
                'level' => ['type' => 'string', 'enum' => CourseEntity::LEVELS, 'description' => 'Pour `edit_course`.'],
            ], ['course', 'action']),
        ];
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $workspace = $conversation->getWorkspace();
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $workspace)
            ?? throw new RuntimeException("Cette formation n'existe pas : vérifie son identifiant avec `find_tutorials`.");
        $action = is_string($input['action'] ?? null) ? $input['action'] : '';

        $view = match ($action) {
            'fill_lesson' => $this->fillLesson($course, $input),
            'add_lesson' => $this->addLesson($course, $input),
            'add_section' => $this->courses->addSection($course, is_string($input['title'] ?? null) ? $input['title'] : ''),
            'remove_lesson' => $this->removeLesson($course, $input),
            'edit_course' => $this->courses->edit($course, $user, array_intersect_key($input, array_flip(['title', 'subtitle', 'description', 'objectives', 'requirements', 'level']))),
            default => throw new RuntimeException("Action inconnue : {$action}."),
        };

        $plannedCount = (int) ($view['planned_count'] ?? 0);

        return [
            'updated' => true,
            'action' => $action,
            'course' => [
                'id' => $view['id'],
                'title' => $view['title'],
                'status' => $view['status'],
                'lessons' => $view['lessons_count'],
                'planned_count' => $plannedCount,
            ],
            'url' => "/app/courses/{$view['id']}",
            'next' => $plannedCount === 0 && $view['status'] === CourseEntity::DRAFT
                ? "Toutes les leçons de la formation sont désormais prêtes (0 leçon « à produire »). Tu peux proposer `publish_course` au créateur dès qu'il souhaite la publier."
                : "Programme mis à jour ({$plannedCount} leçon(s) « à produire » restante(s)).",
        ];
    }

    /** @param array<string,mixed> $input */
    private function fillLesson(CourseEntity $course, array $input): array
    {
        $lesson = $this->courses->find(LessonEntity::class, $input['lesson_id'] ?? null, $course->getWorkspace());
        if ($lesson === null || !$lesson->getSection()->getCourse()->getId()->equals($course->getId())) {
            throw new RuntimeException("Cette leçon n'appartient pas à cette formation : vérifie son identifiant avec `read_course`.");
        }
        $changes = array_intersect_key($input, array_flip(['title', 'type', 'request_id', 'webinar_id', 'body', 'brief', 'url', 'chapters', 'quiz']));

        return $this->courses->editLesson($lesson, $changes);
    }

    /** @param array<string,mixed> $input */
    private function addLesson(CourseEntity $course, array $input): array
    {
        $section = $this->courses->find(CourseSectionEntity::class, $input['section_id'] ?? null, $course->getWorkspace());
        if ($section === null || !$section->getCourse()->getId()->equals($course->getId())) {
            throw new RuntimeException("Cette section n'appartient pas à cette formation : vérifie son identifiant avec `read_course`.");
        }
        $payload = array_intersect_key($input, array_flip(['type', 'title', 'request_id', 'webinar_id', 'body', 'brief', 'url', 'chapters', 'quiz']));

        return $this->courses->addLesson($section, $payload);
    }

    /** @param array<string,mixed> $input */
    private function removeLesson(CourseEntity $course, array $input): array
    {
        $lesson = $this->courses->find(LessonEntity::class, $input['lesson_id'] ?? null, $course->getWorkspace());
        if ($lesson === null || !$lesson->getSection()->getCourse()->getId()->equals($course->getId())) {
            throw new RuntimeException("Cette leçon n'appartient pas à cette formation.");
        }

        return $this->courses->removeLesson($lesson);
    }
}
