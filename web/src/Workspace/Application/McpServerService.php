<?php

declare(strict_types=1);

namespace Workspace\Application;

use Agent\Application\TrainingRequests;
use Agent\Domain\ValueObjects\TrainingSoftware;
use Ai\Application\Agent\CapabilityProfile;
use Assistant\Application\WorkspaceKnowledge;
use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\Credits;
use Billing\Application\Services\PlanEntitlements;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Application\Library;
use Learning\Application\ValueDashboard;
use Learning\Domain\Entities\CourseEntity;
use RuntimeException;
use Shared\Domain\ProviderNames;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\McpTokenEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Lot 15, PR 15.1: External DemoBox MCP Server (`CapabilityProfile::mcpExternal()`,
 * workspace-scoped SHA-256 hashed tokens, verified read tools + Criteria 14 draft tool,
 * `CreditMeter` `mcp:call` metering, HMAC audit trail, and strict `ProviderNames::hide()`).
 */
final class McpServerService
{
    public const TOKEN_PREFIX = 'dbx_mcp_';
    public const PROTOCOL_VERSION = '2025-03-26';

    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private PlanEntitlements $entitlements,
        private Credits $credits,
        private CreditMeter $meter,
        private SecurityAuditTrail $audit,
        private WorkspaceKnowledge $knowledge,
        private Courses $courses,
        private Library $library,
        private ValueDashboard $valueDashboard,
        private TrainingRequests $trainingRequests,
    ) {
    }

    public function isEntitled(WorkspaceEntity $workspace): bool
    {
        return $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_MCP_SERVER);
    }

    /**
     * Per docs/PLAN-2027.md tier matrix: Pro includes MCP read-only tokens;
     * Enterprise unlocks `draft_training_request` (draft-only, Criteria 14).
     */
    public function canDraft(WorkspaceEntity $workspace): bool
    {
        return $this->isEntitled($workspace)
            && $this->entitlements->tierOf($workspace) === PlanEntitlements::TIER_ENTERPRISE;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function listTokens(WorkspaceEntity $workspace): array
    {
        $rows = $this->em->getRepository(McpTokenEntity::class)->findBy(
            ['workspace' => $workspace],
            ['createdAt' => 'DESC'],
        );

        return array_map(static fn(McpTokenEntity $t): array => [
            'id' => (string) $t->getId()->getValue(),
            'label' => $t->getLabel(),
            'prefix' => $t->getTokenPrefix(),
            'scopes' => $t->getScopes(),
            'grant_type' => $t->getGrantType(),
            'client_name' => $t->getClientName(),
            'created_at' => $t->getCreatedAt()->getTimestamp(),
            'last_used_at' => $t->getLastUsedAt()?->getTimestamp(),
            'expires_at' => $t->getExpiresAt()?->getTimestamp(),
            'revoked_at' => $t->getRevokedAt()?->getTimestamp(),
            'active' => !$t->isRevoked() && !$t->isExpired(),
        ], $rows);
    }

    /**
     * Generates a new workspace-scoped MCP bearer token. Raw secret is returned ONCE and never stored.
     *
     * @param array<mixed> $scopes
     * @return array<string,mixed>
     */
    public function createToken(
        WorkspaceEntity $workspace,
        UserEntity $actor,
        string $label,
        array $scopes = [McpTokenEntity::SCOPE_READ],
    ): array {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MCP_SERVER);

        $normalized = McpTokenEntity::normalizeScopes($scopes);
        if (in_array(McpTokenEntity::SCOPE_DRAFT, $normalized, true) && !$this->canDraft($workspace)) {
            throw new FeatureNotIncludedException(
                PlanEntitlements::FEATURE_MCP_SERVER,
                $this->entitlements->tierOf($workspace),
                'La portée « brouillons » du serveur MCP nécessite un forfait Entreprise.',
            );
        }

        $raw = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $hash = hash('sha256', $raw);
        $prefix = substr($raw, 0, 16) . '...';

        $entity = new McpTokenEntity($workspace, $actor, $label, $hash, $prefix, $normalized);
        $this->em->persist($entity);
        $this->em->flush();

        $this->audit->recordBestEffort(
            'mcp.token.created',
            'success',
            'user',
            (string) $actor->getId()->getValue(),
            'mcp_token',
            (string) $entity->getId()->getValue(),
            (string) $workspace->getId()->getValue(),
            ['scopes' => implode(',', $normalized)],
        );

        return [
            'id' => (string) $entity->getId()->getValue(),
            'label' => $entity->getLabel(),
            'prefix' => $entity->getTokenPrefix(),
            'scopes' => $entity->getScopes(),
            'grant_type' => $entity->getGrantType(),
            'client_name' => $entity->getClientName(),
            'token' => $raw,
            'created_at' => $entity->getCreatedAt()->getTimestamp(),
            'active' => true,
        ];
    }

    /**
     * Lot 15, PR 15.2: Issues an OAuth 2.1 bearer access token stored as SHA-256 hash in `mcp_token`.
     *
     * @param list<string> $scopes
     * @return array{access_token:string,token_type:string,expires_in:int,scope:string,token_id:string}
     */
    public function issueOAuthToken(
        WorkspaceEntity $workspace,
        UserEntity $actor,
        string $clientName,
        array $scopes,
        int $ttlSeconds = 86400,
    ): array {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_MCP_SERVER);

        $normalized = McpTokenEntity::normalizeScopes($scopes);
        if (in_array(McpTokenEntity::SCOPE_DRAFT, $normalized, true) && !$this->canDraft($workspace)) {
            $normalized = [McpTokenEntity::SCOPE_READ];
        }

        $raw = self::TOKEN_PREFIX . bin2hex(random_bytes(24));
        $hash = hash('sha256', $raw);
        $prefix = substr($raw, 0, 16) . '...';
        $expiresAt = (new \DateTimeImmutable())->modify('+' . max(300, $ttlSeconds) . ' seconds');

        $entity = new McpTokenEntity(
            $workspace,
            $actor,
            $clientName,
            $hash,
            $prefix,
            $normalized,
            McpTokenEntity::GRANT_OAUTH,
            $clientName,
            $expiresAt,
        );
        $this->em->persist($entity);
        $this->em->flush();

        return [
            'access_token' => $raw,
            'token_type' => 'Bearer',
            'expires_in' => max(300, $ttlSeconds),
            'scope' => implode(' ', $normalized),
            'token_id' => (string) $entity->getId()->getValue(),
        ];
    }

    public function revokeToken(WorkspaceEntity $workspace, UserEntity $actor, string $tokenId): bool
    {
        $tokens = $this->em->getRepository(McpTokenEntity::class)->findBy(['workspace' => $workspace]);
        foreach ($tokens as $t) {
            if ((string) $t->getId()->getValue() === $tokenId) {
                $t->revoke();
                $this->em->flush();

                $this->audit->recordBestEffort(
                    'mcp.token.revoked',
                    'success',
                    'user',
                    (string) $actor->getId()->getValue(),
                    'mcp_token',
                    (string) $t->getId()->getValue(),
                    (string) $workspace->getId()->getValue(),
                );

                return true;
            }
        }

        return false;
    }

    /**
     * Authenticates an external MCP Bearer token in constant time and scopes Doctrine to its workspace.
     */
    public function authenticateBearer(?string $authHeader): ?McpTokenEntity
    {
        if ($authHeader === null || !preg_match('/^\s*Bearer\s+(.+)\s*$/i', $authHeader, $m)) {
            return null;
        }
        $raw = trim($m[1]);
        if ($raw === '' || !str_starts_with($raw, self::TOKEN_PREFIX)) {
            return null;
        }
        $hash = hash('sha256', $raw);

        $token = $this->scope->global(fn(): ?McpTokenEntity => $this->em
            ->getRepository(McpTokenEntity::class)
            ->findOneBy(['tokenHash' => $hash]));

        if (!$token instanceof McpTokenEntity || $token->isRevoked() || $token->isExpired()) {
            return null;
        }
        if (!hash_equals($token->getTokenHash(), $hash)) {
            return null;
        }

        $workspace = $token->getWorkspace();
        $this->scope->enterAsWorkstation($workspace);
        if (!$this->isEntitled($workspace)) {
            return null;
        }
        // For user-authorized OAuth tokens, verify the authorizing user is still active and still manages the workspace.
        if ($token->getGrantType() === McpTokenEntity::GRANT_OAUTH) {
            $creator = $token->getCreatedBy();
            $creatorRole = $creator !== null ? $workspace->roleOf($creator) : null;
            if (
                $creator === null
                || $creator->getStatus() !== \User\Domain\ValueObjects\Status::ACTIVE
                || $creatorRole === null
                || !$creatorRole->canManage()
            ) {
                return null;
            }
        }

        $token->touchLastUsed();
        $this->em->flush();

        return $token;
    }

    /**
     * Effective scopes after checking current workspace tier (downgrade-safe).
     *
     * @return list<string>
     */
    public function effectiveScopes(McpTokenEntity $token): array
    {
        $scopes = [McpTokenEntity::SCOPE_READ];
        if ($token->hasScope(McpTokenEntity::SCOPE_DRAFT) && $this->canDraft($token->getWorkspace())) {
            $scopes[] = McpTokenEntity::SCOPE_DRAFT;
        }

        return $scopes;
    }

    /**
     * Returns MCP tool definitions strictly bounded by `CapabilityProfile::mcpExternal()`.
     *
     * @return list<array<string,mixed>>
     */
    public function toolDefinitions(McpTokenEntity $token): array
    {
        $profile = CapabilityProfile::mcpExternal($this->effectiveScopes($token));
        $catalog = $this->allToolDefinitions();
        $allowed = [];
        foreach ($catalog as $def) {
            if ($profile->allows((string) $def['name'])) {
                $allowed[] = $def;
            }
        }

        return $allowed;
    }

    /**
     * Executes a single MCP tool call with strict capability enforcement, credit check/charge,
     * HMAC audit logging, and `ProviderNames::hide()` sanitization.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     * @throws InsufficientCreditsException
     */
    public function callTool(McpTokenEntity $token, string $name, array $arguments): array
    {
        $workspace = $token->getWorkspace();
        $workspaceId = (string) $workspace->getId()->getValue();
        $tokenId = (string) $token->getId()->getValue();
        $scopes = $this->effectiveScopes($token);
        $profile = CapabilityProfile::mcpExternal($scopes);

        if (!$profile->allows($name)) {
            $this->audit->recordBestEffort(
                'mcp.tool.called',
                'denied',
                'mcp_token',
                $tokenId,
                'mcp_tool',
                $name,
                $workspaceId,
                ['tool' => $name, 'reason' => 'capability_denied'],
            );

            throw new InvalidArgumentException(
                sprintf('Outil MCP non autorisé pour ce jeton : %s.', $name),
            );
        }

        try {
            $this->credits->assertCanConsume($workspace, null, null);
        } catch (InsufficientCreditsException $e) {
            $this->audit->recordBestEffort(
                'mcp.tool.called',
                'denied',
                'mcp_token',
                $tokenId,
                'mcp_tool',
                $name,
                $workspaceId,
                ['tool' => $name, 'reason' => 'credits_exhausted'],
            );

            throw $e;
        }

        try {
            $result = match ($name) {
                'search_knowledge' => $this->runSearchKnowledge($workspace, $arguments),
                'list_courses' => $this->runListCourses($workspace, $arguments),
                'read_course' => $this->runReadCourse($workspace, $arguments),
                'find_tutorials' => $this->runFindTutorials($arguments),
                'get_value_report' => $this->runGetValueReport($workspace, $arguments),
                'draft_training_request' => $this->runDraftTrainingRequest($workspace, $token, $arguments),
                default => throw new InvalidArgumentException('Outil MCP inconnu.'),
            };
        } catch (Throwable $e) {
            $this->audit->recordBestEffort(
                'mcp.tool.called',
                'error',
                'mcp_token',
                $tokenId,
                'mcp_tool',
                $name,
                $workspaceId,
                ['tool' => $name, 'error_class' => $e::class],
            );

            throw new RuntimeException(ProviderNames::hide($e->getMessage()), (int) $e->getCode(), $e);
        }

        $charged = $this->meter->charge(
            'platform',
            ['mcp:call' => 1],
            $name,
            $workspace,
            $token->getCreatedBy(),
        );

        $this->audit->recordBestEffort(
            'mcp.tool.called',
            'success',
            'mcp_token',
            $tokenId,
            'mcp_tool',
            $name,
            $workspaceId,
            [
                'tool' => $name,
                'scope' => $name === 'draft_training_request' ? McpTokenEntity::SCOPE_DRAFT : McpTokenEntity::SCOPE_READ,
                'credits' => round($charged, 4),
            ],
        );

        return self::sanitizeOutput($result);
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function runSearchKnowledge(WorkspaceEntity $workspace, array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new InvalidArgumentException('Le paramètre « query » est requis.');
        }
        $limit = max(1, min(12, (int) ($args['limit'] ?? 6)));
        $kind = is_string($args['kind'] ?? null) ? $args['kind'] : null;

        // The key of the company, made by those who manage it: they read every process.
        $res = $this->knowledge->search($workspace, $query, null, ['kind' => $kind], $limit);

        return [
            'query' => $query,
            'mode' => $res['mode'],
            'chunks_count' => count($res['chunks']),
            'chunks' => $res['chunks'],
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function runListCourses(WorkspaceEntity $workspace, array $args): array
    {
        $statusFilter = is_string($args['status'] ?? null) ? strtolower(trim($args['status'])) : '';
        $limit = max(1, min(50, (int) ($args['limit'] ?? 25)));
        $criteria = ['workspace' => $workspace];
        if ($statusFilter !== '') {
            $criteria['status'] = $statusFilter;
        }
        /** @var list<CourseEntity> $courses */
        $courses = $this->em->getRepository(CourseEntity::class)->findBy(
            $criteria,
            ['updatedAt' => 'DESC'],
            $limit,
        );
        $items = [];
        foreach ($courses as $course) {
            $items[] = [
                'id' => (string) $course->getId()->getValue(),
                'title' => $course->getTitle(),
                'status' => $course->getStatus(),
                'version' => $course->getCurrentVersion(),
                'freshness' => $course->freshness()['status'],
            ];
        }

        return ['count' => count($items), 'courses' => $items];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function runReadCourse(WorkspaceEntity $workspace, array $args): array
    {
        $courseId = trim((string) ($args['course_id'] ?? ''));
        if ($courseId === '') {
            throw new InvalidArgumentException('Le paramètre « course_id » est requis.');
        }
        $course = $this->courses->find(CourseEntity::class, $courseId, $workspace);
        if (!$course instanceof CourseEntity) {
            throw new InvalidArgumentException('Formation introuvable dans cet espace de travail.');
        }
        $view = $this->courses->view($course);

        return [
            'id' => $view['id'],
            'title' => $view['title'],
            'status' => $view['status'],
            'version' => $course->getCurrentVersion(),
            'freshness' => $course->freshness()['status'],
            'sections' => array_map(static fn(array $s): array => [
                'id' => $s['id'],
                'title' => $s['title'],
                'lessons' => array_map(static fn(array $l): array => [
                    'id' => $l['id'],
                    'type' => $l['type'],
                    'title' => $l['title'],
                ], $s['lessons']),
            ], $view['sections']),
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function runFindTutorials(array $args): array
    {
        $query = mb_strtolower(trim((string) ($args['query'] ?? '')));
        $limit = max(1, min(30, (int) ($args['limit'] ?? 15)));
        $tutorials = [];
        foreach ($this->library->items() as $t) {
            if (!empty($t['archived'])) {
                continue;
            }
            $haystack = mb_strtolower(
                (string) ($t['title'] ?? '') . ' '
                . (string) ($t['software']['name'] ?? $t['software_kind'] ?? '') . ' '
                . (string) ($t['description'] ?? ''),
            );
            if ($query !== '' && !str_contains($haystack, $query)) {
                continue;
            }
            $tutorials[] = [
                'id' => (string) ($t['request_id'] ?? ''),
                'title' => (string) ($t['title'] ?? ''),
                'software' => (string) ($t['software']['name'] ?? $t['software_kind'] ?? ''),
                'duration_minutes' => round(((int) ($t['duration_ms'] ?? 0)) / 60000, 1),
            ];
            if (count($tutorials) >= $limit) {
                break;
            }
        }

        return ['count' => count($tutorials), 'tutorials' => $tutorials];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function runGetValueReport(WorkspaceEntity $workspace, array $args): array
    {
        $period = is_string($args['period'] ?? null) ? $args['period'] : '90d';

        return $this->valueDashboard->report($workspace, $period);
    }

    /**
     * Criteria 14: Creates a training request draft ONLY — never triggers recording or publication.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private function runDraftTrainingRequest(
        WorkspaceEntity $workspace,
        McpTokenEntity $token,
        array $args,
    ): array {
        $prompt = trim((string) ($args['prompt'] ?? ''));
        if ($prompt === '' || mb_strlen($prompt) > 2000) {
            throw new InvalidArgumentException('Le paramètre « prompt » est requis (2000 caractères max).');
        }
        $softwareRaw = strtolower(trim((string) ($args['software'] ?? 'web')));
        $software = TrainingSoftware::tryFrom($softwareRaw) ?? TrainingSoftware::WEB;
        $url = is_string($args['url'] ?? null) && trim($args['url']) !== '' ? trim($args['url']) : null;
        $application = is_string($args['application'] ?? null) && trim($args['application']) !== ''
            ? trim($args['application'])
            : null;

        $actor = $token->getCreatedBy() ?? $workspace->getOwner();
        $req = $this->trainingRequests->create($workspace, $actor, $prompt, $software, $url, $application, draft: true);
        $this->em->flush();

        return [
            'status' => 'draft',
            'training_request_id' => (string) $req->getId()->getValue(),
            'software' => $software->value,
            'requires_human_validation' => true,
            'message' => 'Brouillon de demande de tutoriel créé dans DemoBox. Une validation humaine est requise avant tout enregistrement ou publication.',
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function allToolDefinitions(): array
    {
        return [
            [
                'name' => 'search_knowledge',
                'description' => "Recherche sémantique dans la base de connaissances et les procédures (SOP) vérifiées de l'entreprise.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Question ou mots-clés métier à rechercher.'],
                        'kind' => ['type' => 'string', 'enum' => ['all', 'knowledge', 'sop', 'document', 'text', 'url']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'list_courses',
                'description' => "Liste les formations de l'entreprise avec leur statut, version et indicateur de fraîcheur.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['draft', 'published']],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                ],
            ],
            [
                'name' => 'read_course',
                'description' => "Lit la structure vérifiée d'une formation (sections, leçons, version et fraîcheur).",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'course_id' => ['type' => 'string', 'description' => 'UUID de la formation.'],
                    ],
                    'required' => ['course_id'],
                ],
            ],
            [
                'name' => 'find_tutorials',
                'description' => "Recherche dans les tutoriels logiciels filmés et prêts de la bibliothèque de l'entreprise.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Mots-clés du titre ou du logiciel.'],
                        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 30],
                    ],
                ],
            ],
            [
                'name' => 'get_value_report',
                'description' => "Retourne le rapport de valeur et de conformité de l'entreprise sur la période choisie.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'period' => ['type' => 'string', 'enum' => ['30d', '90d', '365d', 'all']],
                    ],
                ],
            ],
            [
                'name' => 'draft_training_request',
                'description' => "Crée un brouillon de demande de tutoriel logiciel dans DemoBox (validation humaine requise avant tout enregistrement ou publication).",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'prompt' => ['type' => 'string', 'description' => 'Consigne métier de la tâche à démontrer.'],
                        'software' => ['type' => 'string', 'enum' => ['web', 'word', 'excel', 'powerpoint', 'application']],
                        'url' => ['type' => 'string', 'description' => "URL de départ (requis si software = 'web')."],
                        'application' => ['type' => 'string', 'description' => "Nom du logiciel (requis si software = 'application')."],
                    ],
                    'required' => ['prompt', 'software'],
                ],
            ],
        ];
    }

    /**
     * Recursively applies `ProviderNames::hide()` to every string in MCP tool outputs.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private static function sanitizeOutput(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $data[$key] = ProviderNames::hide($value);
            } elseif (is_array($value)) {
                $data[$key] = self::sanitizeOutput($value);
            }
        }

        return $data;
    }
}
