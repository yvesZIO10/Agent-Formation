<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * External tools connector via Composio v3.1 API & Streamable HTTP MCP (Lot 10, PR 2).
 *
 * - Strictly isolates each company under Composio `user_id = "ws_{workspaceId}"`.
 * - Manages OAuth Connect Links (`connected_accounts`) without storing raw OAuth tokens locally.
 * - Executes MCP JSON-RPC calls (`tools/list`, `tools/call`) through Composio Tool Router sessions
 *   with mandatory HTTPS/SSRF guard (`GuardedClientInterface::withHttpsOnly()`).
 * - Enforces an explicit per-webinar tool whitelist on public live calls (prompt-injection defense).
 */
final class ComposioConnector
{
    public const API_BASE = 'https://backend.composio.dev/api/v3.1';

    /** Curated toolkits displayed in the workspace integrations UI. */
    public const TOOLKITS = [
        'googlecalendar' => ['name' => 'Google Calendar', 'category' => 'Agenda & RDV', 'description' => 'Vérifier les créneaux et créer des rendez-vous après ou pendant le webinaire.'],
        'calendly' => ['name' => 'Calendly', 'category' => 'Agenda & RDV', 'description' => 'Partager les liens de prise de RDV et suivre les réservations.'],
        'hubspot' => ['name' => 'HubSpot CRM', 'category' => 'CRM & Leads', 'description' => 'Créer ou enrichir automatiquement chaque inscrit et participant dans votre CRM.'],
        'slack' => ['name' => 'Slack', 'category' => 'Équipe', 'description' => 'Alerter votre équipe à chaque inscription, question clé ou clic CTA.'],
        'notion' => ['name' => 'Notion', 'category' => 'Base de connaissances', 'description' => 'Archiver les synthèses Q&A et les nouveaux prospects dans une base Notion.'],
        'gmail' => ['name' => 'Gmail', 'category' => 'Messagerie', 'description' => 'Envoyer des suivis personnalisés depuis la boîte de l’entreprise.'],
        'brevo' => ['name' => 'Brevo', 'category' => 'Marketing', 'description' => 'Ajouter les inscrits à vos listes et campagnes d’e-mailing.'],
        'googlesheets' => ['name' => 'Google Sheets', 'category' => 'Tableur', 'description' => 'Journaliser automatiquement chaque inscrit et son statut de présence.'],
    ];

    private string $apiKey;

    public function __construct(
        private Connection $db,
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private CanonicalPublicUrl $urls,
        private SecurityAuditTrail $audit,
        #[Inject('option.composio.api_key')]
        ?string $apiKey = null,
    ) {
        $envKey = $_ENV['COMPOSIO_API_KEY'] ?? getenv('COMPOSIO_API_KEY');
        $resolved = trim((string) ($apiKey ?: (is_string($envKey) ? $envKey : '')));
        $this->apiKey = $resolved;
    }

    public function isConfigured(): bool
    {
        return $this->apiKey !== '';
    }

    /**
     * Verifies that the platform Composio API key authenticates cleanly against Composio v3.1.
     *
     * @return array{ok:bool,configured:bool,http_status:?int,error:?string}
     */
    public function testConnection(): array
    {
        if (!$this->isConfigured()) {
            return [
                'ok' => false,
                'configured' => false,
                'http_status' => null,
                'error' => 'Aucune clé API Composio n’est configurée.',
            ];
        }

        try {
            $req = $this->requests->createRequest('GET', self::API_BASE . '/toolkits?limit=1')
                ->withHeader('x-api-key', $this->apiKey)
                ->withHeader('Accept', 'application/json');
            $resp = $this->http
                ->withHttpsOnly()
                ->withMaxBytes(65536)
                ->withMaxDuration(15.0)
                ->withIdleTimeout(10.0)
                ->sendRequest($req);
            $status = $resp->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return ['ok' => true, 'configured' => true, 'http_status' => $status, 'error' => null];
            }

            return [
                'ok' => false,
                'configured' => true,
                'http_status' => $status,
                'error' => sprintf('Composio a répondu HTTP %d.', $status),
            ];
        } catch (ClientExceptionInterface|Throwable $e) {
            return [
                'ok' => false,
                'configured' => true,
                'http_status' => null,
                'error' => mb_substr($e->getMessage(), 0, 300),
            ];
        }
    }

    public static function userIdFor(WorkspaceEntity $workspace): string
    {
        return 'ws_' . $workspace->getId();
    }

    /**
     * Lists curated toolkits merged with this company's connection states + recent execution logs.
     *
     * @return array<string,mixed>
     */
    public function overview(WorkspaceEntity $workspace, int $logLimit = 25): array
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $rows = $this->db->fetchAllAssociative(
            'SELECT toolkit, connected_account_id, status, account_label, updated_at FROM composio_connection WHERE workspace_id = ?',
            [$wsBytes],
            [ParameterType::BINARY],
        );
        $byToolkit = [];
        foreach ($rows as $r) {
            $byToolkit[(string) $r['toolkit']] = $r;
        }

        $items = [];
        foreach (self::TOOLKITS as $slug => $meta) {
            $conn = $byToolkit[$slug] ?? null;
            $items[] = [
                'toolkit' => $slug,
                'name' => $meta['name'],
                'category' => $meta['category'],
                'description' => $meta['description'],
                'status' => $conn ? (string) $conn['status'] : 'disconnected',
                'connected_account_id' => is_string($conn['connected_account_id'] ?? null) ? $conn['connected_account_id'] : null,
                'account_label' => is_string($conn['account_label'] ?? null) ? $conn['account_label'] : null,
                'updated_at' => $conn ? self::ts($conn['updated_at']) : null,
            ];
        }

        $logLimit = max(1, min(100, $logLimit));
        $logs = $this->db->fetchAllAssociative(
            "SELECT id, webinar_id, trigger_kind, toolkit, tool_name, status, duration_ms, error_message, created_at
             FROM composio_action_log WHERE workspace_id = ? ORDER BY created_at DESC LIMIT {$logLimit}",
            [$wsBytes],
            [ParameterType::BINARY],
        );

        return [
            'configured' => $this->isConfigured(),
            'composio_user_id' => self::userIdFor($workspace),
            'connections' => $items,
            'logs' => array_map(static fn(array $l): array => [
                'id' => Uuid::fromBytes($l['id'])->toString(),
                'webinar_id' => is_string($l['webinar_id']) ? Uuid::fromBytes($l['webinar_id'])->toString() : null,
                'trigger_kind' => (string) $l['trigger_kind'],
                'toolkit' => (string) $l['toolkit'],
                'tool_name' => (string) $l['tool_name'],
                'status' => (string) $l['status'],
                'duration_ms' => $l['duration_ms'] === null ? null : (int) $l['duration_ms'],
                'error_message' => is_string($l['error_message']) ? $l['error_message'] : null,
                'created_at' => self::ts($l['created_at']),
            ], $logs),
        ];
    }

    /**
     * Initiates a Composio hosted OAuth Connect Link for one toolkit scoped to `ws_{workspaceId}`.
     *
     * @return array{toolkit:string,status:string,connected_account_id:?string,redirect_url:string}
     */
    public function initiateConnection(WorkspaceEntity $workspace, UserEntity $actor, string $toolkit): array
    {
        $slug = self::requireToolkit($toolkit);
        $this->requireConfigured();

        $callback = $this->urls->forPath('/app/company');
        $payload = $this->apiJson('POST', '/connected_accounts', [
            'connection' => ['user_id' => self::userIdFor($workspace)],
            'toolkit' => ['slug' => $slug],
            'redirect_url' => $callback,
        ]);

        $redirectUrl = is_string($payload['redirect_url'] ?? null)
            ? $payload['redirect_url']
            : (is_string($payload['redirectUrl'] ?? null) ? $payload['redirectUrl'] : '');
        if ($redirectUrl === '') {
            throw new RuntimeException('Composio n’a pas renvoyé de lien de connexion OAuth.');
        }

        $accountId = is_string($payload['id'] ?? null) ? $payload['id'] : null;
        $status = strtolower((string) ($payload['status'] ?? 'pending')) === 'active' ? 'active' : 'pending';
        $this->upsertConnection($workspace, $slug, $accountId, $status, null);

        $this->audit->recordBestEffort(
            'learning.composio.connect_initiated',
            'success',
            'user',
            (string) $actor->getId(),
            'workspace',
            (string) $workspace->getId(),
            (string) $workspace->getId(),
            ['toolkit' => $slug, 'connected_account_id' => $accountId],
        );

        return [
            'toolkit' => $slug,
            'status' => $status,
            'connected_account_id' => $accountId,
            'redirect_url' => $redirectUrl,
        ];
    }

    /**
     * Synchronizes connected account statuses from Composio for `ws_{workspaceId}`.
     *
     * @return array<string,mixed>
     */
    public function syncConnections(WorkspaceEntity $workspace): array
    {
        $this->requireConfigured();
        $userId = rawurlencode(self::userIdFor($workspace));
        $payload = $this->apiJson('GET', "/connected_accounts?user_ids={$userId}");
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : (is_array($payload['data'] ?? null) ? $payload['data'] : []);

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $slug = strtolower(trim((string) ($item['toolkit']['slug'] ?? ($item['toolkit'] ?? ''))));
            if ($slug === '' || !isset(self::TOOLKITS[$slug])) {
                continue;
            }
            $rawStatus = strtoupper((string) ($item['status'] ?? 'PENDING'));
            $status = match ($rawStatus) {
                'ACTIVE' => 'active',
                'EXPIRED', 'FAILED' => 'expired',
                default => 'pending',
            };
            $accountId = is_string($item['id'] ?? null) ? $item['id'] : null;
            $label = is_string($item['data']['email'] ?? null)
                ? $item['data']['email']
                : (is_string($item['label'] ?? null) ? $item['label'] : null);
            $this->upsertConnection($workspace, $slug, $accountId, $status, $label);
        }

        return $this->overview($workspace);
    }

    /** Disconnects a toolkit for this workspace (best-effort revoke on Composio + local disconnect). */
    public function disconnect(WorkspaceEntity $workspace, UserEntity $actor, string $toolkit): void
    {
        $slug = self::requireToolkit($toolkit);
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $accountId = $this->db->fetchOne(
            'SELECT connected_account_id FROM composio_connection WHERE workspace_id = ? AND toolkit = ?',
            [$wsBytes, $slug],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        if ($this->isConfigured() && is_string($accountId) && $accountId !== '') {
            try {
                $this->apiJson('DELETE', '/connected_accounts/' . rawurlencode($accountId));
            } catch (Throwable) {
                // Best-effort remote revoke.
            }
        }

        $this->db->executeStatement(
            'UPDATE composio_connection SET status = ?, updated_at = ? WHERE workspace_id = ? AND toolkit = ?',
            ['disconnected', self::nowSql(), $wsBytes, $slug],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        );

        $this->audit->recordBestEffort(
            'learning.composio.disconnected',
            'success',
            'user',
            (string) $actor->getId(),
            'workspace',
            (string) $workspace->getId(),
            (string) $workspace->getId(),
            ['toolkit' => $slug],
        );
    }

    /**
     * Discovers available MCP tools for connected toolkits via Composio Tool Router session + MCP `tools/list`.
     *
     * @param list<string> $toolkits
     * @return list<array{name:string,description:string,input_schema:array<string,mixed>}>
     */
    public function discoverTools(WorkspaceEntity $workspace, array $toolkits = []): array
    {
        $this->requireConfigured();
        $enabled = $toolkits !== []
            ? array_values(array_intersect(array_map('strtolower', $toolkits), array_keys(self::TOOLKITS)))
            : $this->activeToolkits($workspace);
        if ($enabled === []) {
            return [];
        }

        [$mcpUrl, $headers] = $this->openToolRouterSession($workspace, $enabled);
        $rpc = $this->mcpJsonRpc($mcpUrl, $headers, 'tools/list', new \stdClass());
        $tools = is_array($rpc['result']['tools'] ?? null) ? $rpc['result']['tools'] : [];

        $out = [];
        foreach ($tools as $tool) {
            if (!is_array($tool) || !is_string($tool['name'] ?? null)) {
                continue;
            }
            $out[] = [
                'name' => $tool['name'],
                'description' => is_string($tool['description'] ?? null) ? $tool['description'] : '',
                'input_schema' => is_array($tool['inputSchema'] ?? null) ? $tool['inputSchema'] : ['type' => 'object'],
            ];
        }

        return $out;
    }

    /**
     * Executes one MCP tool call via Composio Tool Router, enforcing workspace isolation,
     * active toolkit connection, and strict live whitelist against prompt injection.
     *
     * @param array<string,mixed> $arguments
     * @param list<array{toolkit:string,tool:string}>|null $allowedLiveTools
     * @return array<string,mixed>
     */
    public function executeTool(
        WorkspaceEntity $workspace,
        string $toolkit,
        string $toolName,
        array $arguments,
        string $triggerKind,
        ?string $webinarId = null,
        ?array $allowedLiveTools = null,
    ): array {
        $slug = self::requireToolkit($toolkit);
        $toolName = trim($toolName);
        if ($toolName === '' || mb_strlen($toolName) > 128) {
            throw new InvalidArgumentException('Nom d’outil MCP invalide.');
        }

        // Prompt-injection guardrail: public live sessions may ONLY call tools explicitly whitelisted by the creator.
        if ($triggerKind === 'live_tool') {
            $permitted = false;
            foreach ($allowedLiveTools ?? [] as $entry) {
                if (strtolower((string) ($entry['toolkit'] ?? '')) === $slug && (string) ($entry['tool'] ?? '') === $toolName) {
                    $permitted = true;
                    break;
                }
            }
            if (!$permitted) {
                $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'blocked', 0, 'Outil non autorisé dans la politique live de ce webinaire.', $arguments);
                throw new RuntimeException('Cet outil MCP n’est pas autorisé pendant ce webinaire en direct.');
            }
        }

        $this->requireConfigured();
        if (!in_array($slug, $this->activeToolkits($workspace), true)) {
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'failed', 0, 'Compte externe non connecté.', $arguments);
            throw new RuntimeException("L’outil {$slug} n’est pas connecté pour cette entreprise.");
        }

        $started = microtime(true);
        try {
            [$mcpUrl, $headers] = $this->openToolRouterSession($workspace, [$slug]);
            $rpc = $this->mcpJsonRpc($mcpUrl, $headers, 'tools/call', [
                'name' => $toolName,
                'arguments' => $arguments,
            ]);
            if (isset($rpc['error'])) {
                $msg = is_string($rpc['error']['message'] ?? null) ? $rpc['error']['message'] : 'Erreur MCP Composio.';
                throw new RuntimeException($msg);
            }
            $ms = (int) round((microtime(true) - $started) * 1000);
            $result = is_array($rpc['result'] ?? null) ? $rpc['result'] : ['raw' => $rpc];
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'success', $ms, null, $arguments);

            return $result;
        } catch (Throwable $e) {
            $ms = (int) round((microtime(true) - $started) * 1000);
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'failed', $ms, $e->getMessage(), $arguments);
            throw $e;
        }
    }

    /**
     * Best-effort execution of configured webinar funnel MCP actions on registration / CTA / end.
     *
     * @param array<string,mixed> $mcpPolicy
     * @param array<string,string> $vars
     */
    public function runFunnelActions(
        WorkspaceEntity $workspace,
        string $webinarId,
        array $mcpPolicy,
        string $trigger,
        array $vars,
    ): int {
        if (!$this->isConfigured()) {
            return 0;
        }
        $actions = is_array($mcpPolicy['funnel_actions'] ?? null) ? $mcpPolicy['funnel_actions'] : [];
        $ran = 0;
        foreach ($actions as $action) {
            if (!is_array($action) || (string) ($action['trigger'] ?? '') !== $trigger) {
                continue;
            }
            $toolkit = strtolower(trim((string) ($action['toolkit'] ?? '')));
            $tool = trim((string) ($action['tool'] ?? ''));
            if ($toolkit === '' || $tool === '') {
                continue;
            }
            $rawParams = is_array($action['params'] ?? null) ? $action['params'] : [];
            $resolved = self::interpolateParams($rawParams, $vars);
            try {
                $this->executeTool($workspace, $toolkit, $tool, $resolved, $trigger, $webinarId);
                $ran++;
            } catch (Throwable) {
                // Already recorded in composio_action_log; never disrupt registrant flow.
            }
        }

        return $ran;
    }

    /** @return list<string> */
    public function activeToolkits(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchFirstColumn(
            "SELECT toolkit FROM composio_connection WHERE workspace_id = ? AND status = 'active'",
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );

        return array_values(array_map('strval', $rows));
    }

    /**
     * @param list<string> $toolkits
     * @return array{0:string,1:array<string,string>}
     */
    private function openToolRouterSession(WorkspaceEntity $workspace, array $toolkits): array
    {
        $payload = $this->apiJson('POST', '/tool_router/session', [
            'user_id' => self::userIdFor($workspace),
            'toolkits' => ['enable' => array_values($toolkits)],
        ]);
        $mcpUrl = is_string($payload['mcp']['url'] ?? null)
            ? $payload['mcp']['url']
            : (is_string($payload['mcp_url'] ?? null) ? $payload['mcp_url'] : '');
        if ($mcpUrl === '') {
            throw new RuntimeException('La session Composio Tool Router n’a pas retourné d’URL MCP.');
        }
        $headers = ['x-api-key' => $this->apiKey];
        if (is_array($payload['mcp']['headers'] ?? null)) {
            foreach ($payload['mcp']['headers'] as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $headers[$k] = $v;
                }
            }
        }

        return [$mcpUrl, $headers];
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function apiJson(string $method, string $path, ?array $body = null): array
    {
        $req = $this->requests->createRequest($method, self::API_BASE . $path)
            ->withHeader('x-api-key', $this->apiKey)
            ->withHeader('Accept', 'application/json');
        if ($body !== null) {
            $req = $req
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streams->createStream(json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        }

        try {
            $resp = $this->guardedClient()->sendRequest($req);
        } catch (ClientExceptionInterface $e) {
            throw new RuntimeException('Erreur de communication avec Composio : ' . $e->getMessage(), 0, $e);
        }

        $status = $resp->getStatusCode();
        $raw = (string) $resp->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : [];
        if ($status < 200 || $status >= 300) {
            $err = is_array($decoded) && is_string($decoded['message'] ?? null) ? $decoded['message'] : "HTTP {$status}";
            throw new RuntimeException("Composio a répondu : {$err}");
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Sends a standard MCP Streamable HTTP JSON-RPC 2.0 request to the session MCP endpoint.
     *
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    private function mcpJsonRpc(string $mcpUrl, array $headers, string $method, mixed $params): array
    {
        $rpc = [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params,
        ];
        $req = $this->requests->createRequest('POST', $mcpUrl)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withBody($this->streams->createStream(json_encode($rpc, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
        foreach ($headers as $k => $v) {
            $req = $req->withHeader($k, $v);
        }

        try {
            $resp = $this->guardedClient()->sendRequest($req);
        } catch (ClientExceptionInterface $e) {
            throw new RuntimeException('Erreur d’appel MCP Composio : ' . $e->getMessage(), 0, $e);
        }

        $status = $resp->getStatusCode();
        $raw = trim((string) $resp->getBody());
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException("Le serveur MCP Composio a répondu HTTP {$status}.");
        }
        // Streamable HTTP MCP may answer either plain JSON or SSE `data: {...}`.
        if (str_starts_with($raw, 'event:') || str_starts_with($raw, 'data:')) {
            foreach (explode("\n", $raw) as $line) {
                if (str_starts_with(trim($line), 'data:')) {
                    $candidate = json_decode(trim(substr(trim($line), 5)), true);
                    if (is_array($candidate)) {
                        return $candidate;
                    }
                }
            }
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function upsertConnection(
        WorkspaceEntity $workspace,
        string $toolkit,
        ?string $accountId,
        string $status,
        ?string $label,
    ): void {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $now = self::nowSql();
        $existing = $this->db->fetchOne(
            'SELECT id FROM composio_connection WHERE workspace_id = ? AND toolkit = ?',
            [$wsBytes, $toolkit],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        if ($existing === false) {
            $this->db->insert('composio_connection', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $wsBytes,
                'toolkit' => $toolkit,
                'connected_account_id' => $accountId,
                'status' => $status,
                'account_label' => $label === null ? null : mb_substr($label, 0, 160),
                'created_at' => $now,
                'updated_at' => $now,
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
        } else {
            $this->db->update('composio_connection', [
                'connected_account_id' => $accountId,
                'status' => $status,
                'account_label' => $label === null ? null : mb_substr($label, 0, 160),
                'updated_at' => $now,
            ], ['id' => $existing], ['id' => ParameterType::BINARY]);
        }
    }

    /** @param array<string,mixed> $arguments */
    private function logAction(
        WorkspaceEntity $workspace,
        ?string $webinarId,
        string $triggerKind,
        string $toolkit,
        string $toolName,
        string $status,
        int $durationMs,
        ?string $error,
        array $arguments,
    ): void {
        try {
            $summary = ['keys' => array_slice(array_keys($arguments), 0, 12)];
            $this->db->insert('composio_action_log', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $workspace->getId()->getValue()->getBytes(),
                'webinar_id' => $webinarId !== null && Uuid::isValid($webinarId) ? Uuid::fromString($webinarId)->getBytes() : null,
                'trigger_kind' => mb_substr($triggerKind, 0, 24),
                'toolkit' => mb_substr($toolkit, 0, 64),
                'tool_name' => mb_substr($toolName, 0, 128),
                'status' => $status,
                'duration_ms' => $durationMs,
                'error_message' => $error === null ? null : mb_substr($error, 0, 500),
                'payload_summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                'created_at' => self::nowSql(),
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'webinar_id' => ParameterType::BINARY,
            ]);
        } catch (Throwable) {
            // Best-effort log.
        }
    }

    /** @param array<string,mixed> $params @param array<string,string> $vars @return array<string,mixed> */
    private static function interpolateParams(array $params, array $vars): array
    {
        $replacements = [];
        foreach ($vars as $k => $v) {
            $replacements['{' . $k . '}'] = $v;
        }
        $out = [];
        foreach ($params as $key => $val) {
            if (is_string($val)) {
                $out[$key] = strtr($val, $replacements);
            } elseif (is_array($val)) {
                $out[$key] = self::interpolateParams($val, $vars);
            } else {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    private function guardedClient(): GuardedClientInterface
    {
        return $this->http
            ->withHttpsOnly()
            ->withMaxBytes(512 * 1024)
            ->withMaxDuration(20.0)
            ->withIdleTimeout(12.0);
    }

    private function requireConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new InvalidArgumentException('Composio n’est pas configuré sur la plateforme (clé COMPOSIO_API_KEY manquante).');
        }
    }

    private static function requireToolkit(string $toolkit): string
    {
        $slug = strtolower(trim($toolkit));
        if (!isset(self::TOOLKITS[$slug])) {
            throw new InvalidArgumentException('Outil Composio inconnu.');
        }

        return $slug;
    }

    private static function nowSql(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    private static function ts(mixed $sql): ?int
    {
        if (!is_string($sql) || trim($sql) === '') {
            return null;
        }

        return (new DateTimeImmutable($sql, new DateTimeZone('UTC')))->getTimestamp();
    }
}
