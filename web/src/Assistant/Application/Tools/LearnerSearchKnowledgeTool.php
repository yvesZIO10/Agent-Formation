<?php

declare(strict_types=1);

namespace Assistant\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use ArrayObject;
use Assistant\Application\KnowledgeIndex;
use Assistant\Application\WorkspaceKnowledge;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Learner-safe hybrid RAG search tool (`learner_search_knowledge`).
 * Strictly bounded server-side to `$context->metadata['readable_courses']` and
 * ACL-verified `$context->metadata['readable_sops']` — never leaks drafts, other
 * workspaces, restricted SOPs, or internal company docs to external buyers.
 */
final class LearnerSearchKnowledgeTool implements AgentToolInterface
{
    public function __construct(
        private KnowledgeIndex $index,
        private WorkspaceKnowledge $knowledge,
    ) {
    }

    public function name(): string
    {
        return 'learner_search_knowledge';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Recherche sémantique (hybride) dans les formations accessibles à cet apprenant (vidéos, étapes, transcriptions, leçons texte, replays) et dans les process SOP internes auxquels il a accès. Retourne des extraits numérotés `[1]`, `[2]`… prêts à être cités dans ta réponse.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Mots-clés ou question reformulée pour trouver les extraits pertinents.',
                    ],
                    'scope' => [
                        'type' => 'string',
                        'enum' => ['all', 'courses', 'sops'],
                        'description' => 'Périmètre de recherche : `all` (défaut), `courses` (formations uniquement) ou `sops` (process internes SOP uniquement).',
                    ],
                    'course_id' => [
                        'type' => 'string',
                        'description' => 'UUID optionnel d’une formation précise accessible à l’apprenant.',
                    ],
                ],
                'required' => ['query'],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        $query = trim((string) ($input['query'] ?? ''));
        if ($query === '') {
            return ['found' => false, 'extracts' => [], 'message' => 'Précise une requête de recherche.'];
        }

        /** @var list<string> $readableCourses */
        $readableCourses = is_array($context->metadata['readable_courses'] ?? null)
            ? array_values(array_filter(array_map('strtolower', array_filter($context->metadata['readable_courses'], 'is_string'))))
            : [];
        /** @var list<string> $readableSops */
        $readableSops = is_array($context->metadata['readable_sops'] ?? null)
            ? array_values(array_filter(array_map('strtolower', array_filter($context->metadata['readable_sops'], 'is_string'))))
            : [];

        $scope = is_string($input['scope'] ?? null) ? strtolower(trim($input['scope'])) : 'all';
        if (!in_array($scope, ['all', 'courses', 'sops'], true)) {
            $scope = 'all';
        }

        $targetCourses = $readableCourses;
        $requestedCourse = is_string($input['course_id'] ?? null) ? strtolower(trim($input['course_id'])) : '';
        if ($requestedCourse !== '' && Uuid::isValid($requestedCourse)) {
            $targetCourses = in_array($requestedCourse, $readableCourses, true) ? [$requestedCourse] : [];
        }

        /** @var array<string,true> $lockedLessons */
        $lockedLessons = is_array($context->metadata['locked_lessons'] ?? null)
            ? $context->metadata['locked_lessons']
            : [];

        $wsId = (string) $context->workspace->getId();
        $collected = [];

        if ($scope !== 'sops' && $targetCourses !== []) {
            try {
                $meaning = $this->index->meaning($query);
                $fetchLimit = $lockedLessons === [] ? 6 : min(20, 6 + count($lockedLessons));
                $courseHits = $this->index->search($wsId, $targetCourses, $query, $fetchLimit, $meaning ?? false);
                foreach ($courseHits as $hit) {
                    $lid = isset($hit['lesson']) && is_string($hit['lesson']) ? strtolower($hit['lesson']) : null;
                    if ($lid !== null && isset($lockedLessons[$lid])) {
                        continue;
                    }
                    $collected[] = $hit;
                    if (count($collected) >= 6) {
                        break;
                    }
                }
            } catch (Throwable) {
                // Continue gracefully so SOP search still returns results if Qdrant course search hiccups.
            }
        }

        if ($scope !== 'courses' && $readableSops !== []) {
            try {
                $sopRes = $this->knowledge->searchLearnerSops($context->workspace, $query, 4, $readableSops);
                foreach ($sopRes['chunks'] ?? [] as $chunk) {
                    $collected[] = [
                        'id' => 'sop:' . ($chunk['item_id'] ?? '') . ':' . ($chunk['heading'] ?? ''),
                        'course' => null,
                        'lesson' => null,
                        'sop_id' => (string) ($chunk['item_id'] ?? ''),
                        'label' => (string) ($chunk['label'] ?? 'Process SOP'),
                        'body' => (string) ($chunk['excerpt'] ?? ''),
                        'kind' => 'sop',
                        'start_ms' => null,
                    ];
                }
            } catch (Throwable) {
                // Graceful fallback
            }
        }

        $collector = $context->metadata['hit_collector'] ?? null;
        $out = [];
        foreach (array_slice($collected, 0, 8) as $hit) {
            $citationNumber = self::registerHit($collector, $hit);
            $out[] = [
                'citation' => "[{$citationNumber}]",
                'number' => $citationNumber,
                'kind' => (string) $hit['kind'],
                'label' => (string) $hit['label'],
                'course_id' => $hit['course'] ?? null,
                'lesson_id' => $hit['lesson'] ?? null,
                'sop_id' => $hit['sop_id'] ?? null,
                'start_ms' => $hit['start_ms'] ?? null,
                'excerpt' => (string) $hit['body'],
            ];
        }

        return [
            'found' => $out !== [],
            'count' => count($out),
            'extracts' => $out,
            'hint' => $out !== []
                ? 'Cite chaque information utilisée avec son numéro [N]. Utilise `learner_read_section` avec `lesson_id` ou `sop_id` si un extrait est tronqué.'
                : 'Aucun extrait trouvé pour cette requête. Reformule ou vérifie si le sujet est couvert, sinon appelle `learner_record_gap` et réponds INCONNU.',
        ];
    }

    /**
     * Registers a retrieved extract into the turn's shared citation collector and returns its 1-based number.
     *
     * @param array<string,mixed> $hit
     */
    public static function registerHit(mixed $collector, array $hit): int
    {
        if (!$collector instanceof ArrayObject) {
            return 1;
        }
        $key = self::hitKey($hit);
        $items = $collector->getArrayCopy();
        foreach ($items as $idx => $existing) {
            if (is_array($existing) && self::hitKey($existing) === $key) {
                return $idx + 1;
            }
        }
        $collector->append($hit);

        return $collector->count();
    }

    /** @param array<string,mixed> $hit */
    private static function hitKey(array $hit): string
    {
        if (!empty($hit['id'])) {
            return 'id:' . (string) $hit['id'];
        }

        return implode('|', [
            (string) ($hit['kind'] ?? ''),
            (string) ($hit['course'] ?? ''),
            (string) ($hit['lesson'] ?? ''),
            (string) ($hit['sop_id'] ?? ''),
            (string) ($hit['start_ms'] ?? ''),
            mb_substr((string) ($hit['label'] ?? ''), 0, 80),
        ]);
    }
}
