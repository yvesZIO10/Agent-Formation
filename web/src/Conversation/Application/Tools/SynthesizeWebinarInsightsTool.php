<?php

declare(strict_types=1);

namespace Conversation\Application\Tools;

use Ai\Application\Agent\AgentContext;
use Ai\Application\Agent\AgentToolInterface;
use Ai\Application\LlmGateway;
use Assistant\Application\WorkspaceKnowledge;
use Conversation\Application\ConversationTool;
use Conversation\Domain\Entities\ConversationEntity;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Closed-loop intelligence synthesizer (Chantier 6):
 * Aggregates real objections, pain points, upvoted live Q&A questions, and qualification/onboarding
 * outcomes from Live Agents & Webinars, synthesizes actionable training & SOP recommendations via
 * `LlmGateway::ROLE_FAST`, and can persist the synthesis directly into the Enterprise Knowledge Base
 * (`save_to_knowledge: true`) so future SOPs, courses, tutorials, and live demos learn from real interactions.
 */
final class SynthesizeWebinarInsightsTool implements ConversationTool, AgentToolInterface
{
    public function __construct(
        private WorkspaceMembershipRepositoryInterface $memberships,
        private Connection $db,
        private WorkspaceKnowledge $knowledge,
        private LlmGateway $llm,
    ) {
    }

    public function name(): string
    {
        return 'synthesize_webinar_insights';
    }

    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => "Synthétise les retours réels issus de tes Agents Live, démos 24/7, onboardings et webinaires : questions récurrentes des prospects/apprenants, objections fréquentes, points de blocage, cas d'usage et recommandations concrètes de nouveaux tutos, SOP ou modules de formation. Peut enregistrer automatiquement la synthèse dans la Base de connaissances (`save_to_knowledge: true`) pour boucler la boucle d'apprentissage.",
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'webinar_id' => [
                        'type' => 'string',
                        'description' => 'UUID optionnel d’un Agent Live / webinaire précis (omis = synthèse globale sur tout l’espace).',
                    ],
                    'days' => [
                        'type' => 'integer',
                        'minimum' => 1,
                        'maximum' => 180,
                        'description' => 'Fenêtre temporelle en jours (30 par défaut, 180 max).',
                    ],
                    'save_to_knowledge' => [
                        'type' => 'boolean',
                        'description' => 'true pour enregistrer directement le rapport Markdown dans la Base de connaissances (indexé dans le RAG).',
                    ],
                ],
                'required' => [],
            ],
        ];
    }

    public function execute(AgentContext $context, array $input): array
    {
        if ($context->user === null || !$context->isCreator()) {
            throw new RuntimeException('Seul un créateur peut synthétiser les retours des Agents Live.');
        }

        return $this->synthesize($context->workspace, $context->user, $input);
    }

    public function call(ConversationEntity $conversation, UserEntity $user, array $input): array
    {
        $role = $this->memberships->roleOf($conversation->getWorkspace(), $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur peut synthétiser les retours des Agents Live.');
        }

        return $this->synthesize($conversation->getWorkspace(), $user, $input);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function synthesize(WorkspaceEntity $workspace, UserEntity $user, array $input): array
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $days = isset($input['days']) && is_numeric($input['days']) ? max(1, min(180, (int) $input['days'])) : 30;
        $sinceSql = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->modify("-{$days} days")
            ->format('Y-m-d H:i:s');

        $webinarId = is_string($input['webinar_id'] ?? null) && Uuid::isValid(trim($input['webinar_id']))
            ? strtolower(trim($input['webinar_id']))
            : null;
        $webinarBytes = $webinarId !== null ? Uuid::fromString($webinarId)->getBytes() : null;

        $whereW = 'w.workspace_id = ?';
        $baseParams = [$wsBytes];
        $baseTypes = [ParameterType::BINARY];
        if ($webinarBytes !== null) {
            $whereW .= ' AND w.id = ?';
            $baseParams[] = $webinarBytes;
            $baseTypes[] = ParameterType::BINARY;
        }

        // 1. Gather scored attendee summaries (pain points, objections, use cases, scores)
        $regRows = $this->db->fetchAllAssociative(
            "SELECT w.title AS webinar_title, w.agent_mode, r.qualification_score, r.qualification_tier, r.ai_summary_json, r.attended_at
             FROM webinar_registration r
             INNER JOIN webinar w ON w.id = r.webinar_id
             WHERE {$whereW} AND r.source <> 'dry_run' AND r.attended_at IS NOT NULL AND r.attended_at >= ?
             ORDER BY r.attended_at DESC
             LIMIT 100",
            [...$baseParams, $sinceSql],
            [...$baseTypes, ParameterType::STRING],
        );

        // 2. Gather live upvoted Q&A questions
        $qaRows = $this->db->fetchAllAssociative(
            "SELECT w.title AS webinar_title, q.question, q.upvotes, q.status, q.answer_text
             FROM webinar_question q
             INNER JOIN webinar w ON w.id = q.webinar_id
             WHERE {$whereW} AND q.status <> 'spam' AND q.created_at >= ?
             ORDER BY q.upvotes DESC, q.created_at DESC
             LIMIT 60",
            [...$baseParams, $sinceSql],
            [...$baseTypes, ParameterType::STRING],
        );

        // 3. Gather direct live voice/chat participant questions
        $turnRows = $this->db->fetchAllAssociative(
            "SELECT w.title AS webinar_title, t.content
             FROM webinar_live_turn t
             INNER JOIN webinar w ON w.id = t.webinar_id
             WHERE {$whereW} AND t.is_dry_run = 0 AND t.kind = 'participant_q' AND t.created_at >= ?
             ORDER BY t.created_at DESC
             LIMIT 80",
            [...$baseParams, $sinceSql],
            [...$baseTypes, ParameterType::STRING],
        );

        $scores = [];
        $hotCount = 0;
        $painPoints = [];
        $objections = [];
        $useCases = [];
        $webinarTitles = [];

        foreach ($regRows as $rr) {
            $webinarTitles[(string) $rr['webinar_title']] = true;
            if ($rr['qualification_score'] !== null) {
                $scores[] = (int) $rr['qualification_score'];
            }
            if (($rr['qualification_tier'] ?? '') === 'hot') {
                $hotCount++;
            }
            $sum = is_string($rr['ai_summary_json'] ?? null) ? json_decode($rr['ai_summary_json'], true) : null;
            if (!is_array($sum)) {
                continue;
            }
            if (!empty($sum['use_case']) && is_string($sum['use_case'])) {
                $useCases[] = trim($sum['use_case']);
            }
            foreach ((array) ($sum['pain_points'] ?? []) as $pp) {
                if (is_string($pp) && trim($pp) !== '') {
                    $painPoints[] = trim($pp);
                }
            }
            foreach ((array) ($sum['objections'] ?? []) as $ob) {
                if (is_string($ob) && trim($ob) !== '') {
                    $objections[] = trim($ob);
                }
            }
        }

        $questions = [];
        foreach ($qaRows as $qa) {
            $webinarTitles[(string) $qa['webinar_title']] = true;
            $qText = trim((string) $qa['question']);
            if ($qText !== '') {
                $questions[] = sprintf('[+%d] %s', (int) $qa['upvotes'], $qText);
            }
        }
        foreach ($turnRows as $tr) {
            $webinarTitles[(string) $tr['webinar_title']] = true;
            $tText = trim((string) $tr['content']);
            if ($tText !== '') {
                $questions[] = $tText;
            }
        }

        $attendeesCount = count($regRows);
        $avgScore = $scores !== [] ? (int) round(array_sum($scores) / count($scores)) : null;

        if ($attendeesCount === 0 && $questions === []) {
            return [
                'period_days' => $days,
                'webinar_id' => $webinarId,
                'attendees_count' => 0,
                'questions_count' => 0,
                'summary' => "Aucune interaction réelle d'Agent Live ou de webinaire enregistrée sur les {$days} derniers jours.",
                'top_objections' => [],
                'top_pain_points' => [],
                'recommended_content' => [],
                'saved_kb_item' => null,
            ];
        }

        // Synthesize structured insights via LlmGateway::ROLE_FAST (Anthropic + OpenRouter) with deterministic fallback.
        $synthesis = null;
        if ($this->llm->isConfiguredFor($workspace, LlmGateway::ROLE_FAST)) {
            $digest = [
                'Période : ' . $days . ' derniers jours',
                'Webinaires / Agents Live : ' . implode(', ', array_keys($webinarTitles)),
                sprintf('Participants : %d (score moyen : %s, leads chauds/autonomes : %d)', $attendeesCount, $avgScore !== null ? "{$avgScore}/100" : 'n/a', $hotCount),
                'Cas d’usage identifiés : ' . implode(' | ', array_slice(array_unique($useCases), 0, 15)),
                'Points de blocage : ' . implode(' | ', array_slice(array_unique($painPoints), 0, 20)),
                'Objections : ' . implode(' | ', array_slice(array_unique($objections), 0, 20)),
                'Questions réelles posées : ' . implode(' | ', array_slice(array_unique($questions), 0, 30)),
            ];
            try {
                $synthesisSchema = [
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => [
                        'executive_summary' => ['type' => 'string'],
                        'top_objections' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'top_pain_points' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'frequent_questions' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'recommended_content' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'additionalProperties' => false,
                                'properties' => [
                                    'type' => ['type' => 'string', 'enum' => ['tutorial', 'sop', 'course', 'video', 'faq']],
                                    'title' => ['type' => 'string'],
                                    'why' => ['type' => 'string'],
                                ],
                                'required' => ['type', 'title', 'why'],
                            ],
                        ],
                    ],
                    'required' => ['executive_summary', 'top_objections', 'top_pain_points', 'frequent_questions', 'recommended_content'],
                ];
                $synthesis = $this->llm->completeJson(
                    [['role' => 'user', 'content' => implode("\n", $digest)]],
                    $synthesisSchema,
                    [
                        'workspace' => $workspace,
                        'role' => LlmGateway::ROLE_FAST,
                        'max_tokens' => 1400,
                        'thinking' => ['type' => 'disabled'],
                        'system' => 'Tu es directeur produit et pédagogique. Synthétise ces retours réels d’Agents Live / webinaires en français (max 5 éléments par liste, recommandations concrètes basées uniquement sur les retours observés).',
                    ],
                );
            } catch (Throwable) {
                $synthesis = null;
            }
        }

        $execSummary = is_array($synthesis) && is_string($synthesis['executive_summary'] ?? null)
            ? trim($synthesis['executive_summary'])
            : sprintf(
                'Sur les %d derniers jours, %d participant(s) ont interagi avec vos Agents Live et posé %d question(s).',
                $days,
                $attendeesCount,
                count($questions),
            );
        $topObjections = is_array($synthesis['top_objections'] ?? null)
            ? array_values(array_slice(array_filter(array_map('strval', $synthesis['top_objections'])), 0, 6))
            : array_values(array_slice(array_unique($objections), 0, 6));
        $topPains = is_array($synthesis['top_pain_points'] ?? null)
            ? array_values(array_slice(array_filter(array_map('strval', $synthesis['top_pain_points'])), 0, 6))
            : array_values(array_slice(array_unique($painPoints), 0, 6));
        $frequentQuestions = is_array($synthesis['frequent_questions'] ?? null)
            ? array_values(array_slice(array_filter(array_map('strval', $synthesis['frequent_questions'])), 0, 8))
            : array_values(array_slice(array_unique($questions), 0, 8));
        $recommended = is_array($synthesis['recommended_content'] ?? null)
            ? array_values(array_slice(array_filter($synthesis['recommended_content'], 'is_array'), 0, 6))
            : [];

        $savedKb = null;
        if (($input['save_to_knowledge'] ?? false) === true) {
            $md = ["## Synthèse exécutive ({$days} derniers jours)", '', $execSummary, ''];
            if ($topObjections !== []) {
                $md[] = '## Objections & questions fréquentes';
                foreach (array_merge($topObjections, $frequentQuestions) as $line) {
                    $md[] = '- ' . $line;
                }
                $md[] = '';
            }
            if ($topPains !== []) {
                $md[] = '## Points de blocage observés';
                foreach ($topPains as $line) {
                    $md[] = '- ' . $line;
                }
                $md[] = '';
            }
            if ($recommended !== []) {
                $md[] = '## Contenus recommandés à produire';
                foreach ($recommended as $rec) {
                    $md[] = sprintf('- **%s** (%s) : %s', (string) ($rec['title'] ?? 'Contenu'), (string) ($rec['type'] ?? 'tuto'), (string) ($rec['why'] ?? ''));
                }
            }
            $dateLabel = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('d/m/Y');
            $noteTitle = 'Synthèse Agents Live — ' . $dateLabel;
            $created = $this->knowledge->createText(
                $workspace,
                $user,
                $noteTitle,
                implode("\n", $md),
                null,
                "Synthèse automatique des retours, questions et objections d'Agents Live ({$days} jours).",
                ['agents-live', 'insights', 'faq'],
            );
            $savedKb = ['id' => $created['id'], 'title' => $created['title']];
        }

        return [
            'period_days' => $days,
            'webinar_id' => $webinarId,
            'webinars' => array_keys($webinarTitles),
            'attendees_count' => $attendeesCount,
            'avg_score' => $avgScore,
            'hot_count' => $hotCount,
            'questions_count' => count($questions),
            'executive_summary' => $execSummary,
            'top_objections' => $topObjections,
            'top_pain_points' => $topPains,
            'frequent_questions' => $frequentQuestions,
            'recommended_content' => $recommended,
            'saved_kb_item' => $savedKb,
            'next' => $recommended !== []
                ? 'Tu peux proposer directement au créateur de transformer une recommandation en tuto filmé (`create_training_request`), en vidéo 2D, en formation (`build_course`) ou en note de Base de connaissances (`save_to_knowledge: true`).'
                : 'Présente cette synthèse au créateur et propose d’enregistrer une FAQ ou de créer un contenu ciblé si nécessaire.',
        ];
    }
}
