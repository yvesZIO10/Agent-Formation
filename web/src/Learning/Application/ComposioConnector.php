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

    private const SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    /** Popular quick-start toolkits shown alongside the full dynamic Composio catalog. */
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
        $raw = $apiKey !== null && trim($apiKey) !== ''
            ? $apiKey
            : (is_string($envKey) ? $envKey : '');
        $this->apiKey = self::normalizeApiKey($raw);
    }

    /** Strips accidental shell/env prefixes (`export COMPOSIO_API_KEY=`) or surrounding quotes. */
    public static function normalizeApiKey(?string $raw): string
    {
        $clean = trim((string) $raw);
        if ($clean === '') {
            return '';
        }
        $clean = preg_replace('/^(?:export\s+)?COMPOSIO_API_KEY\s*=\s*/i', '', $clean) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B\"'");

        return trim($clean);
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

            $raw = (string) $resp->getBody();
            $decoded = $raw !== '' ? json_decode($raw, true) : null;
            $detail = is_array($decoded)
                ? (string) ($decoded['error']['message'] ?? $decoded['message'] ?? '')
                : '';
            $detail = trim(str_replace($this->apiKey, '***', $detail));
            $msg = sprintf('Composio a répondu HTTP %d', $status)
                . ($detail !== '' ? ' : ' . mb_substr($detail, 0, 180) : '.');

            return [
                'ok' => false,
                'configured' => true,
                'http_status' => $status,
                'error' => $msg,
            ];
        } catch (ClientExceptionInterface|Throwable $e) {
            return [
                'ok' => false,
                'configured' => true,
                'http_status' => null,
                'error' => mb_substr(str_replace($this->apiKey, '***', $e->getMessage()), 0, 300),
            ];
        }
    }

    public static function userIdFor(WorkspaceEntity $workspace): string
    {
        return 'ws_' . $workspace->getId();
    }

    /**
     * Searches the dynamic Composio v3.1 toolkit catalog (any app supported by Composio,
     * with no platform admin restriction) merged with this company's live connection status.
     *
     * @return array{configured:bool,items:list<array<string,mixed>>,next_cursor:?string,total_items:?int}
     */
    public function searchCatalog(
        WorkspaceEntity $workspace,
        string $search = '',
        ?string $category = null,
        ?string $cursor = null,
        int $limit = 24,
    ): array {
        $byToolkit = $this->workspaceConnectionsMap($workspace);
        $search = trim(mb_substr($search, 0, 80));
        $category = $category !== null ? trim(mb_substr($category, 0, 64)) : null;
        if ($category === '') {
            $category = null;
        }
        $limit = max(1, min(50, $limit));

        if (!$this->isConfigured()) {
            $items = [];
            $needle = mb_strtolower($search);
            foreach (self::TOOLKITS as $slug => $meta) {
                if ($needle !== '' && !str_contains(mb_strtolower($slug . ' ' . $meta['name'] . ' ' . $meta['category'] . ' ' . $meta['description']), $needle)) {
                    continue;
                }
                $conn = $byToolkit[$slug] ?? null;
                $items[] = [
                    'toolkit' => $slug,
                    'name' => $meta['name'],
                    'category' => $meta['category'],
                    'description' => $meta['description'],
                    'logo' => null,
                    'featured' => true,
                    'no_auth' => false,
                    'tools_count' => null,
                    'auth_schemes' => ['OAUTH2'],
                    'status' => $conn ? (string) $conn['status'] : 'disconnected',
                    'connected_account_id' => is_string($conn['connected_account_id'] ?? null) ? $conn['connected_account_id'] : null,
                    'account_label' => is_string($conn['account_label'] ?? null) ? $conn['account_label'] : null,
                ];
            }

            return [
                'configured' => false,
                'items' => array_slice($items, 0, $limit),
                'next_cursor' => null,
                'total_items' => count($items),
            ];
        }

        $params = [
            'limit' => (string) $limit,
            'sort_by' => 'usage',
        ];
        if ($search !== '') {
            $params['search'] = $search;
        }
        if ($category !== null) {
            $params['category'] = $category;
        }
        if ($cursor !== null && trim($cursor) !== '') {
            $params['cursor'] = trim($cursor);
        }

        $payload = $this->apiJson('GET', '/toolkits?' . http_build_query($params), null, 20.0, 2 * 1024 * 1024);
        $rawItems = is_array($payload['items'] ?? null)
            ? $payload['items']
            : (is_array($payload['data'] ?? null) ? $payload['data'] : []);

        $items = [];
        foreach ($rawItems as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $slug = strtolower(trim((string) ($raw['slug'] ?? ($raw['key'] ?? ''))));
            if (!self::isValidSlug($slug)) {
                continue;
            }
            $metaObj = is_array($raw['meta'] ?? null) ? $raw['meta'] : [];
            $curated = self::TOOLKITS[$slug] ?? null;

            $name = is_string($raw['name'] ?? null) && trim($raw['name']) !== ''
                ? trim($raw['name'])
                : ($curated['name'] ?? self::humanizeSlug($slug));

            $description = '';
            if (is_string($metaObj['description'] ?? null) && trim($metaObj['description']) !== '') {
                $description = trim($metaObj['description']);
            } elseif (is_string($raw['description'] ?? null) && trim($raw['description']) !== '') {
                $description = trim($raw['description']);
            } elseif ($curated !== null) {
                $description = $curated['description'];
            }

            $categoryLabel = '';
            if (is_array($metaObj['categories'] ?? null) && isset($metaObj['categories'][0])) {
                $firstCat = $metaObj['categories'][0];
                if (is_array($firstCat) && is_string($firstCat['name'] ?? null)) {
                    $categoryLabel = trim($firstCat['name']);
                } elseif (is_string($firstCat)) {
                    $categoryLabel = trim($firstCat);
                }
            } elseif (is_string($raw['category'] ?? null) && trim($raw['category']) !== '') {
                $categoryLabel = trim($raw['category']);
            } elseif ($curated !== null) {
                $categoryLabel = $curated['category'];
            }

            $logo = self::safeHttpsUrl($metaObj['logo'] ?? ($raw['logo'] ?? null));
            $toolsCount = is_numeric($metaObj['tools_count'] ?? null)
                ? (int) $metaObj['tools_count']
                : (is_numeric($raw['toolCount'] ?? null) ? (int) $raw['toolCount'] : null);
            $noAuth = (bool) ($raw['no_auth'] ?? ($raw['isNoAuth'] ?? false));

            $rawSchemes = is_array($raw['auth_schemes'] ?? null)
                ? $raw['auth_schemes']
                : (is_array($raw['authSchemes'] ?? null) ? $raw['authSchemes'] : []);
            $schemes = array_values(array_filter(array_map(
                static fn(mixed $s): string => is_string($s) ? strtoupper(trim($s)) : '',
                $rawSchemes,
            )));

            $conn = $byToolkit[$slug] ?? null;
            $items[] = [
                'toolkit' => $slug,
                'name' => mb_substr($name, 0, 80),
                'category' => mb_substr($categoryLabel, 0, 64),
                'description' => mb_substr($description, 0, 260),
                'logo' => $logo,
                'featured' => $curated !== null,
                'no_auth' => $noAuth,
                'tools_count' => $toolsCount,
                'auth_schemes' => $schemes,
                'status' => $conn ? (string) $conn['status'] : 'disconnected',
                'connected_account_id' => is_string($conn['connected_account_id'] ?? null) ? $conn['connected_account_id'] : null,
                'account_label' => is_string($conn['account_label'] ?? null) ? $conn['account_label'] : null,
            ];
        }

        $nextCursor = is_string($payload['next_cursor'] ?? null) && $payload['next_cursor'] !== ''
            ? $payload['next_cursor']
            : (is_string($payload['nextCursor'] ?? null) && $payload['nextCursor'] !== '' ? $payload['nextCursor'] : null);
        $totalItems = is_numeric($payload['total_items'] ?? null)
            ? (int) $payload['total_items']
            : (is_numeric($payload['totalItems'] ?? null) ? (int) $payload['totalItems'] : null);

        return [
            'configured' => true,
            'items' => $items,
            'next_cursor' => $nextCursor,
            'total_items' => $totalItems,
        ];
    }

    /**
     * Lists all company connections (both custom Composio catalog apps and featured quick-start
     * toolkits) plus recent execution logs.
     *
     * @return array<string,mixed>
     */
    public function overview(WorkspaceEntity $workspace, int $logLimit = 25): array
    {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $byToolkit = $this->workspaceConnectionsMap($workspace);

        $items = [];
        $seen = [];

        // First: all custom or already-interacted workspace connections (so custom tools like
        // Salesforce, Pipedrive, Airtable, Teams, Mailchimp stay prominently visible).
        foreach ($byToolkit as $slug => $conn) {
            if (!self::isValidSlug($slug)) {
                continue;
            }
            $seen[$slug] = true;
            $curated = self::TOOLKITS[$slug] ?? null;
            $savedMeta = self::decodeMeta($conn['meta_json'] ?? null);
            $items[] = [
                'toolkit' => $slug,
                'name' => $savedMeta['name'] ?? ($curated['name'] ?? self::humanizeSlug($slug)),
                'category' => $savedMeta['category'] ?? ($curated['category'] ?? ''),
                'description' => $savedMeta['description'] ?? ($curated['description'] ?? ''),
                'logo' => $savedMeta['logo'] ?? null,
                'featured' => $curated !== null,
                'status' => (string) $conn['status'],
                'connected_account_id' => is_string($conn['connected_account_id'] ?? null) ? $conn['connected_account_id'] : null,
                'account_label' => is_string($conn['account_label'] ?? null) ? $conn['account_label'] : null,
                'updated_at' => self::ts($conn['updated_at']),
            ];
        }

        // Then: popular quick-start suggestions not yet in composio_connection.
        foreach (self::TOOLKITS as $slug => $meta) {
            if (isset($seen[$slug])) {
                continue;
            }
            $items[] = [
                'toolkit' => $slug,
                'name' => $meta['name'],
                'category' => $meta['category'],
                'description' => $meta['description'],
                'logo' => null,
                'featured' => true,
                'status' => 'disconnected',
                'connected_account_id' => null,
                'account_label' => null,
                'updated_at' => null,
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
     * Initiates a Composio hosted OAuth Connect Link for ANY toolkit scoped to `ws_{workspaceId}`.
     *
     * Uses Composio v3.1 Tool Router managed OAuth (`POST /tool_router/session` -> `/link`) as the
     * primary zero-configuration path so any app in Composio's catalog connects without pre-creating
     * an Auth Config in the Composio dashboard.
     *
     * @param array<string,?string>|null $meta
     * @return array{toolkit:string,status:string,connected_account_id:?string,redirect_url:string}
     */
    public function initiateConnection(
        WorkspaceEntity $workspace,
        UserEntity $actor,
        string $toolkit,
        ?array $meta = null,
    ): array {
        $slug = self::requireToolkit($toolkit);
        $this->requireConfigured();

        $callback = $this->urls->forPath('/app/company?tab=integrations');
        $session = $this->apiJson('POST', '/tool_router/session', [
            'user_id' => self::userIdFor($workspace),
            'toolkits' => ['enable' => [$slug]],
        ]);
        $sessionId = is_string($session['session_id'] ?? null)
            ? $session['session_id']
            : (is_string($session['id'] ?? null) ? $session['id'] : '');
        if ($sessionId === '') {
            throw new RuntimeException('La session Composio Tool Router n’a pas renvoyé d’identifiant.');
        }

        $payload = $this->apiJson('POST', '/tool_router/session/' . rawurlencode($sessionId) . '/link', [
            'toolkit' => $slug,
            'callback_url' => $callback,
        ]);

        $redirectUrl = is_string($payload['redirect_url'] ?? null)
            ? $payload['redirect_url']
            : (is_string($payload['redirectUrl'] ?? null) ? $payload['redirectUrl'] : '');
        if ($redirectUrl === '') {
            throw new RuntimeException('Composio n’a pas renvoyé de lien de connexion OAuth.');
        }

        $accountId = is_string($payload['connected_account_id'] ?? null)
            ? $payload['connected_account_id']
            : (is_string($payload['id'] ?? null) ? $payload['id'] : null);
        $status = strtolower((string) ($payload['status'] ?? 'pending')) === 'active' ? 'active' : 'pending';
        $this->upsertConnection($workspace, $slug, $accountId, $status, null, self::sanitizeMeta($meta));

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
     * Synchronizes connected account statuses from Composio for `ws_{workspaceId}` across ALL toolkits.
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
            if (!self::isValidSlug($slug)) {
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
            $tkMeta = is_array($item['toolkit'] ?? null) ? self::sanitizeMeta([
                'name' => is_string($item['toolkit']['name'] ?? null) ? $item['toolkit']['name'] : null,
                'logo' => is_string($item['toolkit']['logo'] ?? null) ? $item['toolkit']['logo'] : null,
            ]) : null;
            $this->upsertConnection($workspace, $slug, $accountId, $status, $label, $tkMeta);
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
     * Discovers real executable Composio tools for the given (or active) toolkits via
     * Composio v3.1 REST `GET /tools?toolkit_slug=...` (unlike Tool Router MCP `tools/list`,
     * which only returns Composio's 6 meta-tools).
     *
     * @param list<string> $toolkits
     * @return list<array{name:string,slug:string,label:string,toolkit:string,description:string,input_schema:array<string,mixed>,required_params:list<string>}>
     */
    public function discoverTools(WorkspaceEntity $workspace, array $toolkits = [], string $search = ''): array
    {
        $this->requireConfigured();
        $enabled = $toolkits !== []
            ? array_values(array_filter(
                array_map(static fn(string $t): string => strtolower(trim($t)), $toolkits),
                static fn(string $t): bool => self::isValidSlug($t),
            ))
            : $this->activeToolkits($workspace);
        if ($enabled === []) {
            return [];
        }

        $search = trim(mb_substr($search, 0, 80));
        $out = [];

        foreach (array_slice($enabled, 0, 5) as $tk) {
            $rawItems = [];
            $cursor = null;
            $pageLimit = 200;
            $maxPages = $search === '' ? 2 : 1;

            for ($page = 0; $page < $maxPages; $page++) {
                $params = [
                    'toolkit_slug' => $tk,
                    'limit' => (string) $pageLimit,
                ];
                if ($search !== '') {
                    $params['search'] = $search;
                }
                if ($cursor !== null && $cursor !== '') {
                    $params['cursor'] = $cursor;
                }
                try {
                    // Tool schemas for rich toolkits (HubSpot, Slack, Notion, Stripe…) routinely span 1–2 MB per page.
                    $payload = $this->apiJson('GET', '/tools?' . http_build_query($params), null, 25.0, 6 * 1024 * 1024);
                } catch (RuntimeException $e) {
                    if ($page === 0 && $pageLimit > 50) {
                        $pageLimit = 50;
                        $params['limit'] = '50';
                        $payload = $this->apiJson('GET', '/tools?' . http_build_query($params), null, 25.0, 6 * 1024 * 1024);
                    } elseif ($rawItems !== []) {
                        break;
                    } else {
                        throw $e;
                    }
                }
                $items = is_array($payload['items'] ?? null)
                    ? $payload['items']
                    : (is_array($payload['data'] ?? null) ? $payload['data'] : []);
                foreach ($items as $it) {
                    if (is_array($it)) {
                        $rawItems[] = $it;
                    }
                }
                $nextCursor = is_string($payload['next_cursor'] ?? null)
                    ? trim($payload['next_cursor'])
                    : (is_string($payload['nextCursor'] ?? null) ? trim($payload['nextCursor']) : '');
                if ($nextCursor === '' || count($items) < $pageLimit) {
                    break;
                }
                $cursor = $nextCursor;
            }

            $tkDisplay = self::TOOLKITS[$tk]['name'] ?? ucfirst($tk);
            foreach (ComposioToolCurator::curate($rawItems, $tk, $tkDisplay) as $curated) {
                $out[] = $curated;
            }
        }

        return $out;
    }

    /**
     * Executes one Composio tool via Composio v3.1 `POST /tools/execute/{tool_slug}`,
     * enforcing workspace isolation (`ws_{workspaceId}` + `connected_account_id`),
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
        if ($toolName === '' || mb_strlen($toolName) > 128 || preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $toolName) !== 1) {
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
        $activeConn = $this->db->fetchAssociative(
            "SELECT connected_account_id FROM composio_connection WHERE workspace_id = ? AND toolkit = ? AND status = 'active'",
            [$workspace->getId()->getValue()->getBytes(), $slug],
            [ParameterType::BINARY, ParameterType::STRING],
        );
        if ($activeConn === false) {
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'failed', 0, 'Compte externe non connecté.', $arguments);
            throw new RuntimeException("L’outil {$slug} n’est pas connecté pour cette entreprise.");
        }

        $started = microtime(true);
        $timeout = str_starts_with($triggerKind, 'funnel_') ? 10.0 : 20.0;
        try {
            $execBody = [
                'user_id' => self::userIdFor($workspace),
                'arguments' => $arguments !== [] ? $arguments : new \stdClass(),
            ];
            if (is_string($activeConn['connected_account_id'] ?? null) && trim($activeConn['connected_account_id']) !== '') {
                $execBody['connected_account_id'] = trim($activeConn['connected_account_id']);
            }
            $result = $this->apiJson('POST', '/tools/execute/' . rawurlencode($toolName), $execBody, $timeout);
            if (($result['successful'] ?? null) === false) {
                $err = is_string($result['error'] ?? null) && trim($result['error']) !== ''
                    ? trim($result['error'])
                    : 'Erreur lors de l’exécution de l’outil Composio.';
                throw new RuntimeException($err);
            }
            $ms = (int) round((microtime(true) - $started) * 1000);
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'success', $ms, null, $arguments);

            return is_array($result['data'] ?? null) ? $result['data'] : $result;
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
            if (!empty($action['only_hot']) && $trigger === 'funnel_end') {
                $tier = strtolower(trim((string) ($vars['qualification_tier'] ?? '')));
                if ($tier !== 'hot') {
                    continue;
                }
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
    private function apiJson(string $method, string $path, ?array $body = null, float $timeout = 20.0, int $maxBytes = 512 * 1024): array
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
            $resp = $this->guardedClient($timeout, $maxBytes)->sendRequest($req);
        } catch (ClientExceptionInterface $e) {
            throw new RuntimeException('Erreur de communication avec Composio : ' . str_replace($this->apiKey, '***', $e->getMessage()), 0, $e);
        }

        $status = $resp->getStatusCode();
        $raw = (string) $resp->getBody();
        $decoded = $raw !== '' ? json_decode($raw, true) : [];
        if ($status < 200 || $status >= 300) {
            $err = is_array($decoded)
                ? (string) ($decoded['error']['message'] ?? $decoded['message'] ?? "HTTP {$status}")
                : "HTTP {$status}";
            $err = str_replace($this->apiKey, '***', $err);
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

    /** @param array<string,string>|null $meta */
    private function upsertConnection(
        WorkspaceEntity $workspace,
        string $toolkit,
        ?string $accountId,
        string $status,
        ?string $label,
        ?array $meta = null,
    ): void {
        $wsBytes = $workspace->getId()->getValue()->getBytes();
        $now = self::nowSql();
        $existing = $this->db->fetchAssociative(
            'SELECT id, meta_json FROM composio_connection WHERE workspace_id = ? AND toolkit = ?',
            [$wsBytes, $toolkit],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        $mergedMeta = self::decodeMeta($existing['meta_json'] ?? null);
        if ($meta !== null) {
            foreach ($meta as $k => $v) {
                if ($v !== '') {
                    $mergedMeta[$k] = $v;
                }
            }
        }
        $metaJson = $mergedMeta !== []
            ? json_encode($mergedMeta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;

        if ($existing === false) {
            $this->db->insert('composio_connection', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $wsBytes,
                'toolkit' => $toolkit,
                'connected_account_id' => $accountId,
                'status' => $status,
                'account_label' => $label === null ? null : mb_substr($label, 0, 160),
                'meta_json' => $metaJson,
                'created_at' => $now,
                'updated_at' => $now,
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
        } else {
            $this->db->update('composio_connection', [
                'connected_account_id' => $accountId,
                'status' => $status,
                'account_label' => $label === null ? null : mb_substr($label, 0, 160),
                'meta_json' => $metaJson,
                'updated_at' => $now,
            ], ['id' => $existing['id']], ['id' => ParameterType::BINARY]);
        }
    }

    /** @return array<string,array<string,mixed>> */
    private function workspaceConnectionsMap(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT toolkit, connected_account_id, status, account_label, meta_json, updated_at
             FROM composio_connection
             WHERE workspace_id = ?
             ORDER BY FIELD(status, \'active\', \'pending\', \'expired\', \'disconnected\'), updated_at DESC',
            [$workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        $byToolkit = [];
        foreach ($rows as $r) {
            $byToolkit[(string) $r['toolkit']] = $r;
        }

        return $byToolkit;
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

    private function guardedClient(float $maxDuration = 20.0, int $maxBytes = 512 * 1024): GuardedClientInterface
    {
        return $this->http
            ->withHttpsOnly()
            ->withMaxBytes($maxBytes)
            ->withMaxDuration($maxDuration)
            ->withIdleTimeout(min(12.0, $maxDuration));
    }

    private function requireConfigured(): void
    {
        if (!$this->isConfigured()) {
            throw new InvalidArgumentException('Composio n’est pas configuré sur la plateforme (clé COMPOSIO_API_KEY manquante).');
        }
    }

    private static function isValidSlug(string $slug): bool
    {
        return $slug !== '' && preg_match(self::SLUG_PATTERN, $slug) === 1;
    }

    private static function requireToolkit(string $toolkit): string
    {
        $slug = strtolower(trim($toolkit));
        if (!self::isValidSlug($slug)) {
            throw new InvalidArgumentException('Identifiant d’outil Composio invalide.');
        }

        return $slug;
    }

    private static function humanizeSlug(string $slug): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $slug));
    }

    private static function safeHttpsUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }
        $clean = trim($url);
        if ($clean === '' || mb_strlen($clean) > 512) {
            return null;
        }
        $parts = parse_url($clean);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            return null;
        }

        return $clean;
    }

    /** @param array<string,?string>|null $meta @return array<string,string>|null */
    private static function sanitizeMeta(?array $meta): ?array
    {
        if ($meta === null) {
            return null;
        }
        $clean = [];
        if (is_string($meta['name'] ?? null) && trim($meta['name']) !== '') {
            $clean['name'] = mb_substr(trim($meta['name']), 0, 80);
        }
        if (is_string($meta['category'] ?? null) && trim($meta['category']) !== '') {
            $clean['category'] = mb_substr(trim($meta['category']), 0, 64);
        }
        if (is_string($meta['description'] ?? null) && trim($meta['description']) !== '') {
            $clean['description'] = mb_substr(trim($meta['description']), 0, 260);
        }
        $logo = self::safeHttpsUrl($meta['logo'] ?? null);
        if ($logo !== null) {
            $clean['logo'] = $logo;
        }

        return $clean !== [] ? $clean : null;
    }

    /** @return array<string,string> */
    private static function decodeMeta(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach (['name', 'category', 'description', 'logo'] as $key) {
            if (is_string($decoded[$key] ?? null) && trim($decoded[$key]) !== '') {
                $out[$key] = trim($decoded[$key]);
            }
        }

        return $out;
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
