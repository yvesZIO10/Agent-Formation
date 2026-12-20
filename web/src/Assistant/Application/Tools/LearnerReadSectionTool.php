<?php

declare(strict_types=1);

namespace Assistant\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Assistant\Application\WorkspaceKnowledge;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;

/**
 * Learner-safe deep reader tool (`learner_read_section`).
 * Reads the complete ordered chunks of ONE lesson or the full published Markdown of ONE SOP,
 * strictly enforcing server-side `readable_courses` / `readable_sops` entitlements.
 */
final class LearnerReadSectionTool implements AgentToolInterface
{
    public function __construct(
        private Connection $db,
        private WorkspaceKnowledge $knowledge,
    ) {
    }

    public function name(): string
    {
        return 'learner_read_section';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Lit l'intégralité d'une leçon (étapes et transcription complètes) ou d'un process SOP publié auquel l'apprenant a accès, lorsqu'un extrait de recherche est trop court ou tronqué.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'lesson_id' => [
                        'type' => 'string',
                        'description' => 'UUID de la leçon à lire en entier (issu de learner_search_knowledge ou du contexte courant).',
                    ],
                    'sop_id' => [
                        'type' => 'string',
                        'description' => 'UUID du process SOP publié à lire en entier (issu de learner_search_knowledge).',
                    ],
                ],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        /** @var list<string> $readableCourses */
        $readableCourses = is_array($context->metadata['readable_courses'] ?? null)
            ? array_values(array_filter(array_map('strtolower', array_filter($context->metadata['readable_courses'], 'is_string'))))
            : [];
        /** @var list<string> $readableSops */
        $readableSops = is_array($context->metadata['readable_sops'] ?? null)
            ? array_values(array_filter(array_map('strtolower', array_filter($context->metadata['readable_sops'], 'is_string'))))
            : [];
        $collector = $context->metadata['hit_collector'] ?? null;

        $sopId = is_string($input['sop_id'] ?? null) ? strtolower(trim($input['sop_id'])) : '';
        if ($sopId !== '') {
            $sop = $this->knowledge->readPublishedSop($context->workspace, $sopId, $readableSops);
            if ($sop === null) {
                return ['found' => false, 'error' => "Ce process SOP n'est pas accessible ou n'existe pas."];
            }
            $text = $sop['content_markdown'];
            $truncated = false;
            if (mb_strlen($text) > 16000) {
                $text = mb_substr($text, 0, 16000);
                $truncated = true;
            }
            $citation = LearnerSearchKnowledgeTool::registerHit($collector, [
                'id' => 'sop-full:' . $sop['id'],
                'course' => null,
                'lesson' => null,
                'sop_id' => $sop['id'],
                'label' => "Process SOP › {$sop['title']}",
                'body' => mb_substr($text, 0, 600),
                'kind' => 'sop',
                'start_ms' => null,
            ]);

            return [
                'found' => true,
                'kind' => 'sop',
                'citation' => "[{$citation}]",
                'number' => $citation,
                'sop_id' => $sop['id'],
                'title' => $sop['title'],
                'published_version' => $sop['published_version'],
                'content' => $text,
                'truncated' => $truncated,
            ];
        }

        $lessonId = is_string($input['lesson_id'] ?? null) ? strtolower(trim($input['lesson_id'])) : '';
        if ($lessonId === '' || !Uuid::isValid($lessonId)) {
            return ['found' => false, 'error' => 'Précise `lesson_id` ou `sop_id`.'];
        }

        /** @var array<string,true> $lockedLessons */
        $lockedLessons = is_array($context->metadata['locked_lessons'] ?? null)
            ? $context->metadata['locked_lessons']
            : [];
        if (isset($lockedLessons[$lessonId])) {
            return ['found' => false, 'error' => 'Cette leçon est encore verrouillée dans votre parcours.'];
        }

        $wsBytes = $context->workspace->getId()->getValue()->getBytes();
        $lessonBytes = Uuid::fromString($lessonId)->getBytes();

        $lessonRow = $this->db->fetchAssociative(
            'SELECT l.id, l.title, s.course_id, c.title AS course_title'
            . ' FROM lesson l'
            . ' INNER JOIN course_section s ON s.id = l.course_section_id'
            . ' INNER JOIN course c ON c.id = s.course_id'
            . ' WHERE l.id = ? AND l.workspace_id = ?',
            [$lessonBytes, $wsBytes],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        if (!$lessonRow) {
            return ['found' => false, 'error' => 'Leçon introuvable.'];
        }

        $courseId = strtolower(Uuid::fromBytes((string) $lessonRow['course_id'])->toString());
        if (!in_array($courseId, $readableCourses, true)) {
            return ['found' => false, 'error' => "Cette leçon n'appartient pas aux formations accessibles."];
        }

        $rows = $this->db->fetchAllAssociative(
            'SELECT id, kind, label, body, start_ms FROM knowledge_chunk'
            . ' WHERE workspace_id = ? AND course_id = ? AND lesson_id = ?'
            . ' ORDER BY position ASC LIMIT 12',
            [$wsBytes, Uuid::fromString($courseId)->getBytes(), $lessonBytes],
            [ParameterType::BINARY, ParameterType::BINARY, ParameterType::BINARY],
        );
        if ($rows === []) {
            return ['found' => false, 'error' => 'Aucun contenu indexé pour cette leçon.'];
        }

        $chunks = [];
        foreach ($rows as $row) {
            $hit = [
                'id' => Uuid::fromBytes((string) $row['id'])->toString(),
                'course' => $courseId,
                'lesson' => $lessonId,
                'sop_id' => null,
                'kind' => (string) $row['kind'],
                'label' => (string) $row['label'],
                'body' => (string) $row['body'],
                'start_ms' => $row['start_ms'] === null ? null : (int) $row['start_ms'],
            ];
            $citation = LearnerSearchKnowledgeTool::registerHit($collector, $hit);
            $chunks[] = [
                'citation' => "[{$citation}]",
                'number' => $citation,
                'label' => $hit['label'],
                'start_ms' => $hit['start_ms'],
                'body' => $hit['body'],
            ];
        }

        return [
            'found' => true,
            'kind' => 'lesson',
            'course_id' => $courseId,
            'course_title' => (string) $lessonRow['course_title'],
            'lesson_id' => $lessonId,
            'lesson_title' => (string) $lessonRow['title'],
            'chunks' => $chunks,
        ];
    }
}
