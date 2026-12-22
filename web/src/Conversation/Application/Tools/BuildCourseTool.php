<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Agent\Application\TrainingRequests;
use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Conversation\Domain\Entities\ConversationEntity;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use RuntimeException;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;

/**
 * Builds a complete course programme in draft (PR 4): combines ready tutorials/videos from
 * the library, written Markdown lessons, links, quizzes, and « à produire » (`planned`) slots
 * that block publication until filled progressively via `manage_course_lessons`.
 * Runs only on the click of its confirmation card (ConversationToolbox::CONFIRMED).
 */
final class BuildCourseTool extends TrainingTool implements AgentToolInterface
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
        return 'build_course';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Propose de créer une formation complète, en brouillon, avec tout son programme : sections, tutos/vidéos déjà prêts de la bibliothèque (`find_tutorials`), Agents Live d'onboarding ou webinaires (`webinar`), fiches écrites (`text`), quiz (`quiz`), liens (`link`) ET leçons « à produire » (`planned`) pour les vidéos pas encore tournées ou créées. "
                . "Pour chaque objectif, relie la règle à un exemple résolu et à une preuve de maîtrise. Pour le quiz, invente un cas de transfert avec des données différentes des exemples fournis, des choix plausibles et une correction motivée. Ne crée pas de règle métier supplémentaire. "
                . "Les leçons « à produire » apparaissent clairement dans le programme et bloquent la publication tant qu'elles ne sont pas remplies au fil de l'eau (via `manage_course_lessons`). "
                . "Une carte apparaît dans le fil : seul le clic du créateur crée la formation, jamais une réponse écrite. La publication reste une décision séparée (`publish_course`).",
            'input_schema' => $this->schema([
                'title' => ['type' => 'string', 'description' => 'Le titre de la formation, ' . CourseEntity::TITLE_MAX . ' caractères au plus.'],
                'subtitle' => ['type' => 'string', 'description' => 'Une phrase qui dit pour qui et pourquoi.'],
                'description' => ['type' => 'string', 'description' => 'Ce dont parle la formation, en texte simple.'],
                'objectives' => ['type' => 'array', 'maxItems' => CourseEntity::LINES_MAX, 'items' => ['type' => 'string'], 'description' => 'Ce que la personne saura faire, une ligne courte chacun.'],
                'requirements' => ['type' => 'array', 'maxItems' => CourseEntity::LINES_MAX, 'items' => ['type' => 'string'], 'description' => 'Prérequis éventuels, une ligne chacun.'],
                'level' => ['type' => 'string', 'enum' => CourseEntity::LEVELS],
                'sections' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => Courses::SECTIONS_MAX,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'title' => ['type' => 'string'],
                            'lessons' => [
                                'type' => 'array',
                                'minItems' => 1,
                                'description' => 'Les leçons de la section dans leur ordre : mix libre de `tutorial`, `webinar` (Agent Live / Onboarding), `text`, `link`, `quiz` et `planned` (leçon « à produire »).',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'type' => ['type' => 'string', 'enum' => ['tutorial', 'webinar', 'text', 'link', 'quiz', 'planned']],
                                        'title' => ['type' => 'string', 'description' => 'Titre de la leçon (optionnel pour tutorial/webinar : reprend le titre existant).'],
                                        'request_id' => ['type' => 'string', 'description' => 'Requis si type=tutorial : identifiant du tuto prêt (de find_tutorials).'],
                                        'webinar_id' => ['type' => 'string', 'description' => 'Requis si type=webinar : identifiant de l’Agent Live / Onboarding / Webinaire (de find_tutorials.webinars).'],
                                        'brief' => ['type' => 'string', 'description' => 'Pour type=planned : ce que cette leçon « à produire » devra montrer (ex. vidéo animée 45 s sur…, tuto filmé dans Excel pour…).'],
                                        'body' => ['type' => 'string', 'description' => 'Pour type=text : contenu Markdown complet de la fiche/leçon écrite. Pour type=link : notes optionnelles ou chapitres horodatés (`[mm:ss] Titre — détail`).'],
                                        'url' => ['type' => 'string', 'description' => 'Pour type=link : adresse HTTPS (YouTube, Vimeo, Loom ou page web).'],
                                        'chapters' => [
                                            'type' => 'array',
                                            'description' => 'Pour type=link (vidéo YouTube/Vimeo/Loom chapitrée sans téléchargement) : chapitres cliquables permettant de sauter au bon moment dans le lecteur embarqué.',
                                            'items' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'start_s' => ['type' => 'integer', 'description' => 'Position en secondes (ex. 0, 135).'],
                                                    'time' => ['type' => 'string', 'description' => 'Alternative lisible `mm:ss` (ex. `02:15`).'],
                                                    'title' => ['type' => 'string', 'description' => 'Titre du chapitre.'],
                                                    'description' => ['type' => 'string', 'description' => 'Résumé court du passage (optionnel).'],
                                                ],
                                                'required' => ['title'],
                                            ],
                                        ],
                                        'quiz' => [
                                            'type' => 'object',
                                            'description' => 'Pour type=quiz : règles et questions (`type`: single|multiple|true_false|blank, `prompt`, `choices`, `answers`).',
                                            'properties' => [
                                                'pass_percent' => ['type' => 'integer'],
                                                'questions' => [
                                                    'type' => 'array',
                                                    'items' => [
                                                        'type' => 'object',
                                                        'properties' => [
                                                            'type' => ['type' => 'string', 'enum' => ['single', 'multiple', 'true_false', 'blank']],
                                                            'prompt' => ['type' => 'string'],
                                                            'choices' => ['type' => 'array', 'items' => ['type' => 'string']],
                                                            'answers' => ['type' => 'array', 'items' => ['type' => ['integer', 'boolean', 'string']]],
                                                            'explanation' => ['type' => 'string'],
                                                        ],
                                                        'required' => ['type', 'prompt', 'answers'],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                    'required' => ['type'],
                                ],
                            ],
                            'tutorials' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'string'], 'description' => 'Raccourci alternatif si la section ne contient que des identifiants de tutos prêts (de find_tutorials).'],
                        ],
                        'required' => ['title'],
                    ],
                ],
            ], ['title', 'sections']),
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut bâtir une formation.');
        }

        return $this->assembleCourse($context->workspace, $context->user, $input);
    }

    protected function run(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        return $this->assembleCourse($conversation->getWorkspace(), $user, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function assembleCourse(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $sections = [];
        foreach (is_array($input['sections'] ?? null) ? $input['sections'] : [] as $s) {
            if (!is_array($s) || !is_string($s['title'] ?? null)) {
                throw new RuntimeException('Chaque section doit avoir un titre et des leçons (ou tutos).');
            }
            if (is_array($s['lessons'] ?? null)) {
                $sections[] = ['title' => $s['title'], 'lessons' => array_values($s['lessons'])];
            } elseif (is_array($s['tutorials'] ?? null)) {
                $sections[] = ['title' => $s['title'], 'tutorials' => array_values($s['tutorials'])];
            } else {
                throw new RuntimeException("La section « {$s['title']} » doit contenir `lessons` ou `tutorials`.");
            }
        }
        $course = $this->courses->assemble($workspace, $user, (string) ($input['title'] ?? ''), $input, $sections);
        $plannedCount = (int) ($course['planned_count'] ?? 0);

        return [
            'built' => true,
            'course' => [
                'id' => $course['id'],
                'title' => $course['title'],
                'status' => $course['status'],
                'lessons' => $course['lessons_count'],
                'planned_count' => $plannedCount,
            ],
            'sections' => array_map(static fn(array $sec): array => [
                'id' => $sec['id'],
                'title' => $sec['title'],
                'lessons' => array_map(static fn(array $l): array => array_filter([
                    'id' => $l['id'],
                    'type' => $l['type'],
                    'title' => $l['title'],
                    'planned' => !empty($l['planned']) ? true : null,
                ], static fn(mixed $v): bool => $v !== null), $sec['lessons']),
            ], $course['sections']),
            'url' => "/app/courses/{$course['id']}",
            'next' => $plannedCount > 0
                ? "La formation complète est créée en brouillon avec {$plannedCount} leçon(s) « à produire » (elles bloquent la publication jusqu'à être remplies). Propose au créateur de produire la première leçon « à produire » (en vidéo animée ou en tuto filmé) puis utilise `manage_course_lessons` pour la placer directement dans son emplacement."
                : "La formation complète est créée en brouillon et toutes ses leçons sont prêtes. Propose au créateur de l'ouvrir pour la vérifier ou de lancer `publish_course` pour la publier aux salariés.",
        ];
    }
}
