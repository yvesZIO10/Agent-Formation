<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Ai\Application\Agent\AgentConfirmedWhenInterface;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Application\ConfirmedWhen;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Application\Quizzes;
use Learning\Application\QuizWriter;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
use Learning\Domain\Entities\LessonEntity;
use Learning\Domain\Entities\QuizEntity;
use Learning\Domain\Entities\QuizQuestionEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Writes the quiz of a course (lot 6, palier 3): a new quiz lesson at the
 * end of a section, or the quiz of a lesson changed. Its learners see a
 * published course at once: there, it waits for the click of its card;
 * on a draft, it runs.
 */
final class WriteQuizTool extends TrainingTool implements ConfirmedWhen, AgentToolInterface, AgentConfirmedWhenInterface
{
    public function __construct(
        TrainingRequests $requests,
        WorkspaceMembershipRepositoryInterface $memberships,
        private Courses $courses,
        private Quizzes $quizzes,
        private QuizWriter $writer,
    ) {
        parent::__construct($requests, $memberships);
    }

    public function name(): string
    {
        return 'write_quiz';
    }

    public function needsConfirmation(ConversationEntity|AgentContext $target, array $input): bool
    {
        $workspace = $target instanceof AgentContext ? $target->workspace : $target->getWorkspace();
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $workspace);

        return $course !== null && $course->getStatus() === CourseEntity::PUBLISHED;
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Écrit le quiz d'une formation : avec `lesson`, le quiz de cette leçon est remplacé ; avec `section`, une leçon de quiz s'ajoute à la fin de la section. "
                . 'Appelle read_course avant, pour les identifiants et les questions déjà écrites : pour ajouter ou corriger une question, renvoie toute la liste. '
                . "Sans `questions`, avec `generate`, l'IA écrit de 5 à 10 questions depuis les tutos et textes placés avant le quiz dans sa section. "
                . "Sur une formation publiée, une carte apparaît : seul le clic du créateur l'applique, jamais une réponse écrite. Sur un brouillon, c'est fait tout de suite.",
            'input_schema' => $this->schema([
                'course' => ['type' => 'string', 'description' => "L'identifiant de la formation."],
                'lesson' => ['type' => 'string', 'description' => "L'identifiant de la leçon de quiz à changer (read_course)."],
                'section' => ['type' => 'string', 'description' => "Sans `lesson` : l'identifiant de la section où ajouter le quiz, à la fin."],
                'title' => ['type' => 'string', 'description' => 'Le titre de la leçon : « Quiz » par défaut.'],
                'generate' => ['type' => 'boolean', 'description' => "Sans `questions` : l'IA écrit les questions."],
                'questions' => ['type' => 'array', 'maxItems' => QuizEntity::QUESTIONS_MAX, 'description' => 'Toutes les questions du quiz, dans leur ordre : elles remplacent les précédentes.', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'type' => ['type' => 'string', 'enum' => QuizQuestionEntity::TYPES],
                        'prompt' => ['type' => 'string', 'description' => 'L\'énoncé. Pour blank, ___ (trois tirets bas) une fois, à la place du mot manquant.'],
                        'choices' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'single et multiple : de 2 à 8 choix. Vide pour les autres.'],
                        'answers' => ['type' => 'array', 'items' => ['type' => ['integer', 'boolean', 'string']], 'description' => 'single : [rang du bon choix, 0 pour le premier] ; multiple : les rangs ; true_false : [true] ou [false] ; blank : les réponses acceptées.'],
                        'explanation' => ['type' => 'string', 'description' => 'Une phrase montrée dans la correction.'],
                    ],
                    'required' => ['type', 'prompt', 'answers'],
                ]],
                'pass_percent' => ['type' => 'integer', 'description' => 'Le seuil de réussite, de 1 à 100 : 80 par défaut.'],
                'time_limit_minutes' => ['type' => 'integer', 'description' => 'Le chronomètre en minutes, 0 pour aucun.'],
                'attempts_max' => ['type' => 'integer', 'description' => "Le nombre d'essais, de 1 à 20 ; 0 pour illimité."],
            ], ['course']),
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null) {
            throw new RuntimeException('Authentification requise pour modifier un quiz.');
        }
        $this->checkCreator($context->workspace, $context->user);

        return $this->runForWorkspace($context->workspace, $input);
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->runForWorkspace($conversation->getWorkspace(), $input);
    }

    /** @param array<string,mixed> $input */
    private function runForWorkspace(WorkspaceEntity $workspace, array $input): array
    {
        $course = $this->courses->find(CourseEntity::class, $input['course'] ?? null, $workspace)
            ?? throw new RuntimeException("Cette formation n'existe pas : reprends son identifiant avec find_tutorials.");
        $lesson = null;
        if (isset($input['lesson'])) {
            $lesson = $this->courses->find(LessonEntity::class, $input['lesson'], $workspace);
            if ($lesson === null || !$lesson->getSection()->getCourse()->getId()->equals($course->getId()) || $lesson->getType() !== LessonEntity::QUIZ) {
                throw new RuntimeException("Cette leçon de quiz n'est pas dans la formation : reprends son identifiant avec read_course.");
            }
            $section = $lesson->getSection();
        } else {
            $section = $this->courses->find(CourseSectionEntity::class, $input['section'] ?? null, $workspace);
            if ($section === null || !$section->getCourse()->getId()->equals($course->getId())) {
                throw new RuntimeException('Donne `lesson`, ou la `section` où ajouter le quiz : leurs identifiants viennent de read_course.');
            }
        }

        $quiz = [];
        foreach (['pass_percent' => 'pass_percent', 'attempts_max' => 'attempts_max'] as $from => $to) {
            if (is_int($input[$from] ?? null)) {
                $quiz[$to] = $from === 'attempts_max' && $input[$from] === 0 ? null : $input[$from];
            }
        }
        if (is_int($input['time_limit_minutes'] ?? null)) {
            $quiz['time_limit_s'] = $input['time_limit_minutes'] === 0 ? null : $input['time_limit_minutes'] * 60;
        }
        if (is_array($input['questions'] ?? null)) {
            $quiz['questions'] = $input['questions'];
        } elseif (($input['generate'] ?? false) === true) {
            $quiz['questions'] = $this->writer->draft($section, $lesson);
        }
        $title = is_string($input['title'] ?? null) ? $input['title'] : null;

        if ($lesson !== null) {
            $this->courses->editLesson($lesson, ($title === null ? [] : ['title' => $title]) + ['quiz' => $quiz]);
        } else {
            $view = $this->courses->addLesson($section, ['type' => LessonEntity::QUIZ, 'title' => $title ?? '', 'quiz' => $quiz]);
            $made = array_values(array_filter($view['sections'], static fn(array $s): bool => $s['id'] === (string) $section->getId()))[0]['lessons'] ?? [];
            $lesson = $this->courses->find(LessonEntity::class, end($made)['id'] ?? null, $workspace)
                ?? throw new RuntimeException("Le quiz n'a pas été ajouté.");
        }
        $rules = $this->quizzes->rules($this->quizzes->of($lesson));

        return [
            'written' => true,
            'lesson' => ['id' => (string) $lesson->getId(), 'title' => $lesson->getTitle()],
            'quiz' => $rules,
            'course' => ['id' => (string) $course->getId(), 'title' => $course->getTitle(), 'status' => $course->getStatus()],
            'url' => "/app/courses/{$course->getId()}",
            // On a published course, it ran on the click of its card: Claude does not see the click, it is told here.
            'applied' => $course->getStatus() === CourseEntity::PUBLISHED
                ? 'Appliqué après le clic du créateur sur la carte : les apprenants de la formation publiée voient déjà ce quiz.'
                : 'Appliqué au brouillon : aucun apprenant ne le voit avant la publication.',
            'next' => $rules['questions_count'] === 0
                ? "Le quiz n'a pas encore de question : propose de les écrire, sinon la formation ne pourra pas être publiée."
                : "Dis au créateur ce que contient le quiz, que c'est appliqué, et qu'il peut le relire dans le constructeur.",
        ];
    }
}
