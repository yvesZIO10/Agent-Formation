<?php

declare(strict_types=1);

namespace Learning\Application;

use Billing\Application\Services\CreditMeter;
use Billing\Application\Services\Credits;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Container\Attributes\Inject;
use InvalidArgumentException;
use Presentation\Security\CanonicalPublicUrl;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Http\GuardedClientInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * External tools connector via Composio v3.1 API & Streamable HTTP MCP (Lot 10, PR 2).
 *
 * - Strictly isolates each company under Composio `user_id = "ws_{workspaceId}"`.
 * - Manages OAuth Connect Links (`connected_accounts`) without storing raw OAuth tokens locally.
 * - Lists and executes tools through the Composio REST API (`GET /tools`, `POST /tools/execute/{slug}`)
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

    /** Composio bills each call; 0,005 $ beyond the quota of its Standard plan (05/12). */
    public const DEFAULT_PRICE_PER_CALL = 0.005;
    /** A call from the chat takes this much of the creator's plan: 60 calls, one minute. */
    public const DEFAULT_SECONDS_PER_CALL = 1;

    private float $pricePerCall;

    private int $secondsPerCall;

    public function __construct(
        private Connection $db,
        private GuardedClientInterface $http,
        private RequestFactoryInterface $requests,
        private StreamFactoryInterface $streams,
        private CanonicalPublicUrl $urls,
        private SecurityAuditTrail $audit,
        private Credits $credits,
        private CreditMeter $meter,
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        #[Inject('option.composio.api_key')]
        ?string $apiKey = null,
        // What one call costs us, and what it takes from the plan of the creator who makes it from the chat (05/12).
        #[Inject('option.composio.price_per_call_usd')]
        mixed $pricePerCall = null,
        #[Inject('option.composio.seconds_per_call')]
        mixed $secondsPerCall = null,
    ) {
        $this->pricePerCall = is_numeric($pricePerCall) && (float) $pricePerCall >= 0 ? (float) $pricePerCall : self::DEFAULT_PRICE_PER_CALL;
        $this->secondsPerCall = is_numeric($secondsPerCall) && (int) $secondsPerCall >= 0 ? (int) $secondsPerCall : self::DEFAULT_SECONDS_PER_CALL;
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

    /** What a call takes from the plan of the creator who makes it: seconds of their minutes. 0: nothing. */
    public function secondsPerCall(): int
    {
        return $this->secondsPerCall;
    }

    /**
     * An action that only reads, told by its name (`NOTION_FETCH_DATA`, `SLACK_LIST_ALL_CHANNELS`): it may run
     * without a click. Anything else, or anything unclear, writes. The first verb after the app decides, and a
     * writing word anywhere makes it a write.
     */
    public static function isReadOnlyAction(string $toolSlug): bool
    {
        $upper = strtoupper(trim($toolSlug));
        if (preg_match('/(?:^|_)(?:CREATE|SEND|POST|UPDATE|DELETE|REMOVE|ADD|INSERT|UPLOAD|MOVE|COPY|SHARE|INVITE|ARCHIVE|PUBLISH|REPLY|FORWARD|SET|EDIT|PATCH|PUT|WRITE|APPEND|REPLACE|RENAME|MARK|STAR|PIN|UNPIN|JOIN|LEAVE|KICK|BAN|SCHEDULE|CANCEL|APPROVE|REJECT|ASSIGN|TRIGGER|RUN|EXECUTE|START|STOP|ENABLE|DISABLE|CLOSE|OPEN|LOCK|MERGE|PURGE|TRANSFER|PAY|CHARGE|REFUND|BOOK|REACT|DRAFT|MODIFY|CHANGE|SUBMIT|IMPORT|SYNC|CLEAR|RESET|RESTORE|EMPTY|TRASH)(?:_|$)/', $upper) === 1) {
            return false;
        }

        return preg_match('/^[A-Z0-9]+_(?:GET|LIST|SEARCH|FETCH|READ|FIND|RETRIEVE|QUERY|LOOKUP|VIEW|DESCRIBE|COUNT|CHECK|SHOW|BROWSE|EXPORT|DOWNLOAD)(?:_|$)/', $upper) === 1;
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
        } catch (ClientExceptionInterface | Throwable $e) {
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
                'connected_by' => is_string($conn['connected_by_name'] ?? null) && $conn['connected_by_name'] !== '' ? $conn['connected_by_name'] : null,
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
                'connected_by' => null,
                'updated_at' => null,
            ];
        }

        $logLimit = max(1, min(100, $logLimit));
        $logs = $this->db->fetchAllAssociative(
            "SELECT l.id, l.webinar_id, l.trigger_kind, l.toolkit, l.tool_name, l.status, l.duration_ms, l.cost_micro_usd, l.error_message, l.created_at,
                    TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name
             FROM composio_action_log l LEFT JOIN user u ON u.id = l.user_id
             WHERE l.workspace_id = ? ORDER BY l.created_at DESC LIMIT {$logLimit}",
            [$wsBytes],
            [ParameterType::BINARY],
        );

        return [
            'configured' => $this->isConfigured(),
            'composio_user_id' => self::userIdFor($workspace),
            'connections' => $items,
            'usage' => $this->usage($workspace),
            'logs' => array_map(static fn(array $l): array => [
                'id' => Uuid::fromBytes($l['id'])->toString(),
                'webinar_id' => is_string($l['webinar_id']) ? Uuid::fromBytes($l['webinar_id'])->toString() : null,
                'trigger_kind' => (string) $l['trigger_kind'],
                'toolkit' => (string) $l['toolkit'],
                'tool_name' => (string) $l['tool_name'],
                'status' => (string) $l['status'],
                'duration_ms' => $l['duration_ms'] === null ? null : (int) $l['duration_ms'],
                'cost_usd' => round((int) $l['cost_micro_usd'] / 1_000_000, 6),
                'user' => is_string($l['user_name']) && $l['user_name'] !== '' ? $l['user_name'] : null,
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

        $callback = $this->urls->forPath('/app/integrations');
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
        $this->upsertConnection($workspace, $slug, $accountId, $status, null, self::sanitizeMeta($meta), $actor);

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

        // Each try of a connection leaves an account at Composio, the ones given up expired: one app keeps its best
        // account, an active one first, then the most recent (seen on 06/12: four tries, the oldest read last won).
        $rank = static fn(array $it): array => [
            match (strtoupper((string) ($it['status'] ?? ''))) {
                'ACTIVE' => 3,
                'INITIATED', 'INITIALIZING', 'PENDING' => 2,
                default => 1,
            },
            (string) ($it['updated_at'] ?? $it['created_at'] ?? ''),
        ];
        $best = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $slug = strtolower(trim((string) ($item['toolkit']['slug'] ?? ($item['toolkit'] ?? ''))));
            if (!isset($best[$slug]) || $rank($item) > $rank($best[$slug])) {
                $best[$slug] = $item;
            }
        }

        foreach ($best as $item) {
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

    /** Who connected this tool of the company: their id, or null when unknown (connected before 05/12). */
    public function connectedBy(WorkspaceEntity $workspace, string $toolkit): ?string
    {
        $by = $this->db->fetchOne(
            'SELECT connected_by FROM composio_connection WHERE workspace_id = ? AND toolkit = ?',
            [$workspace->getId()->getValue()->getBytes(), self::requireToolkit($toolkit)],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        return is_string($by) && strlen($by) === 16 ? Uuid::fromBytes($by)->toString() : null;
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
     * @return list<array{name:string,slug:string,label:string,toolkit:string,description:string,input_schema:array<string,mixed>,required_params:list<string>,read_only?:bool}>
     */
    public function discoverTools(WorkspaceEntity $workspace, array $toolkits = [], string $search = '', bool $everything = false): array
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

            if ($everything) {
                // The chat's agent sees every action of the app in its own words, the writing ones too: a click
                // of the creator lets them through (05/12).
                foreach (array_slice($rawItems, 0, $search === '' ? 60 : 30) as $raw) {
                    $toolSlug = is_string($raw['slug'] ?? null) ? trim($raw['slug']) : '';
                    if ($toolSlug === '' || stripos((string) ($raw['name'] ?? ''), 'deprecated') !== false) {
                        continue;
                    }
                    $schema = is_array($raw['input_parameters'] ?? null) ? $raw['input_parameters'] : ['type' => 'object'];
                    $out[] = [
                        'name' => $toolSlug,
                        'slug' => $toolSlug,
                        'label' => is_string($raw['name'] ?? null) ? $raw['name'] : $toolSlug,
                        'toolkit' => $tk,
                        'description' => mb_substr(trim((string) ($raw['description'] ?? '')), 0, 400),
                        'input_schema' => $schema,
                        'required_params' => is_array($schema['required'] ?? null) ? array_values(array_map('strval', $schema['required'])) : [],
                        'read_only' => self::isReadOnlyAction($toolSlug),
                    ];
                }
                continue;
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
     * @param list<array<string,mixed>>|null $allowedLiveTools Decoded `mcp_policy_json`, checked entry by entry.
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
        ?UserEntity $by = null,
        ?string $conversationId = null,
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
                $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'blocked', 0, 'Outil non autorisé dans la politique live de ce webinaire.', $arguments, $by, $conversationId);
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
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'failed', 0, 'Compte externe non connecté.', $arguments, $by, $conversationId);
            throw new RuntimeException("L’outil {$slug} n’est pas connecté pour cette entreprise.");
        }

        // The company pays, before anything leaves, in the name of the creator in the chat or of the creator of the Live
        // agent for its calls. A company with no credit left is refused; it tops up (crédit unifié).
        $payer = $by ?? $this->creatorOfAgent($workspace, $webinarId);
        try {
            $this->scope->within($workspace, fn() => $this->credits->assertCanConsume($workspace));
        } catch (InsufficientCreditsException) {
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'blocked', 0, 'Crédit épuisé.', $arguments, $payer, $conversationId);
            throw new ConnectorPlanExhausted('Le crédit de l’entreprise est épuisé : rechargez-le dans Configuration › Abonnement.');
        }

        $started = microtime(true);
        $cost = 0;
        $timeout = str_starts_with($triggerKind, 'funnel_') ? 10.0 : 20.0;
        try {
            $execBody = [
                'user_id' => self::userIdFor($workspace),
                'arguments' => $arguments !== [] ? $arguments : new \stdClass(),
            ];
            if (is_string($activeConn['connected_account_id'] ?? null) && trim($activeConn['connected_account_id']) !== '') {
                $execBody['connected_account_id'] = trim($activeConn['connected_account_id']);
            }
            // From here, Composio counts the call, failed or not: it costs.
            $cost = (int) round($this->pricePerCall * 1_000_000);
            $result = $this->apiJson('POST', '/tools/execute/' . rawurlencode($toolName), $execBody, $timeout);
            // An « Instant » tool, paid on Composio's own account, says its exact price.
            if (is_numeric($result['instant_charge']['amount'] ?? null)) {
                $cost += (int) round((float) $result['instant_charge']['amount'] * 1_000_000);
            }
            if (($result['successful'] ?? null) === false) {
                $err = is_string($result['error'] ?? null) && trim($result['error']) !== ''
                    ? trim($result['error'])
                    : 'Erreur lors de l’exécution de l’outil Composio.';
                throw new RuntimeException($err);
            }
            $ms = (int) round((microtime(true) - $started) * 1000);
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'success', $ms, null, $arguments, $payer, $conversationId, $cost);
            // ponytail: an « Instant » tool's own price is logged, not charged; a line of its own when they are used.
            $this->scope->within($workspace, fn() => $this->meter->charge('composio', ['composio:call' => 1], "$slug/$toolName", $workspace, $payer));

            return is_array($result['data'] ?? null) ? $result['data'] : $result;
        } catch (Throwable $e) {
            $ms = (int) round((microtime(true) - $started) * 1000);
            $this->logAction($workspace, $webinarId, $triggerKind, $slug, $toolName, 'failed', $ms, $e->getMessage(), $arguments, $payer, $conversationId, $cost);
            // A call that failed is not charged (the founder, 05/12).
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

    /**
     * This month's calls of a company, from our journal: all of them, those of the chat, and what they cost.
     *
     * @return array{calls:int,chat_calls:int,cost_usd:float,since:string}
     */
    public function usage(WorkspaceEntity $workspace): array
    {
        $since = (new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        $row = $this->db->fetchAssociative(
            "SELECT COUNT(*) AS calls, COALESCE(SUM(trigger_kind = 'chat'), 0) AS chat_calls, COALESCE(SUM(cost_micro_usd), 0) AS cost
             FROM composio_action_log WHERE workspace_id = ? AND created_at >= ? AND (status = 'success' OR cost_micro_usd > 0)",
            [$workspace->getId()->getValue()->getBytes(), $since],
            [ParameterType::BINARY, ParameterType::STRING],
        ) ?: [];

        return [
            'calls' => (int) ($row['calls'] ?? 0),
            'chat_calls' => (int) ($row['chat_calls'] ?? 0),
            'cost_usd' => round((int) ($row['cost'] ?? 0) / 1_000_000, 4),
            'since' => $since,
        ];
    }

    /**
     * This month's calls of every company, ours next to Composio's own count (`/project/usage/tool_calls` by
     * `user_id`), for the platform: what we pay, and whether our journal misses some.
     *
     * @return array{composio_available:bool,companies:list<array{workspace_id:string,name:string,calls:int,cost_usd:float,composio_calls:?int}>}
     */
    public function platformUsage(): array
    {
        $since = new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC'));
        $rows = $this->db->fetchAllAssociative(
            "SELECT l.workspace_id, w.name, COUNT(*) AS calls, COALESCE(SUM(l.cost_micro_usd), 0) AS cost
             FROM composio_action_log l JOIN workspace w ON w.id = l.workspace_id
             WHERE l.created_at >= ? AND (l.status = 'success' OR l.cost_micro_usd > 0)
             GROUP BY l.workspace_id, w.name ORDER BY cost DESC",
            [$since->format('Y-m-d H:i:s')],
        );
        $theirs = null;
        if ($this->isConfigured()) {
            try {
                $answer = $this->apiJson('POST', '/project/usage/tool_calls', [
                    'from' => $since->getTimestamp() * 1000,
                    'to' => (new DateTimeImmutable())->getTimestamp() * 1000,
                    'group_by' => 'user_id',
                    'limit' => 1000,
                ]);
                $theirs = [];
                foreach (is_array($answer['groups'] ?? null) ? $answer['groups'] : [] as $group) {
                    if (is_array($group) && is_string($group['key'] ?? null)) {
                        $theirs[$group['key']] = (int) ($group['event_count'] ?? $group['total_quantity'] ?? 0);
                    }
                }
            } catch (Throwable) {
                // Composio's count is a check, not a need: ours is shown alone.
            }
        }

        return [
            'composio_available' => $theirs !== null,
            'companies' => array_map(static function (array $r) use ($theirs): array {
                $id = Uuid::fromBytes($r['workspace_id'])->toString();

                return [
                    'workspace_id' => $id,
                    'name' => (string) $r['name'],
                    'calls' => (int) $r['calls'],
                    'cost_usd' => round((int) $r['cost'] / 1_000_000, 4),
                    'composio_calls' => $theirs === null ? null : ($theirs['ws_' . $id] ?? 0),
                ];
            }, $rows),
        ];
    }

    /**
     * This month's calls each person paid, from the chat or by their Live agents, keyed by the hex of their id (as `CreatorMinutes`).
     *
     * @return array<string,int>
     */
    public function chatCallsByPerson(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT LOWER(HEX(user_id)) AS person, COUNT(*) AS calls FROM composio_action_log
             WHERE workspace_id = ? AND status = 'success' AND user_id IS NOT NULL AND created_at >= ?
             GROUP BY user_id",
            [$workspace->getId()->getValue()->getBytes(), (new DateTimeImmutable('first day of this month 00:00:00', new DateTimeZone('UTC')))->format('Y-m-d H:i:s')],
            [ParameterType::BINARY, ParameterType::STRING],
        );

        return array_column(array_map(static fn(array $r): array => [(string) $r['person'], (int) $r['calls']], $rows), 1, 0);
    }

    /** Who pays the calls of a Live agent: the one who created it, or the owner when they have left the company. */
    private function creatorOfAgent(WorkspaceEntity $workspace, ?string $webinarId): ?UserEntity
    {
        if ($webinarId === null || !Uuid::isValid($webinarId)) {
            return null;
        }
        $creator = $this->db->fetchOne(
            'SELECT created_by FROM webinar WHERE id = ? AND workspace_id = ?',
            [Uuid::fromString($webinarId)->getBytes(), $workspace->getId()->getValue()->getBytes()],
            [ParameterType::BINARY, ParameterType::BINARY],
        );
        $user = is_string($creator) && strlen($creator) === 16
            ? $this->em->find(UserEntity::class, new Id(Uuid::fromBytes($creator)->toString()))
            : null;

        return $user instanceof UserEntity && $workspace->roleOf($user) !== null ? $user : $workspace->getOwner();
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

    /** @param array<string,string>|null $meta */
    private function upsertConnection(
        WorkspaceEntity $workspace,
        string $toolkit,
        ?string $accountId,
        string $status,
        ?string $label,
        ?array $meta = null,
        ?UserEntity $by = null,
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
                'connected_by' => $by?->getId()->getValue()->getBytes(),
                'meta_json' => $metaJson,
                'created_at' => $now,
                'updated_at' => $now,
            ], ['id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY, 'connected_by' => ParameterType::BINARY]);
        } else {
            // A new connection is the one who made it; a status read from Composio keeps who it was.
            $this->db->update('composio_connection', [
                'connected_account_id' => $accountId,
                'status' => $status,
                'account_label' => $label === null ? null : mb_substr($label, 0, 160),
                'meta_json' => $metaJson,
                'updated_at' => $now,
            ] + ($by === null ? [] : ['connected_by' => $by->getId()->getValue()->getBytes()]), ['id' => $existing['id']], ['id' => ParameterType::BINARY, 'connected_by' => ParameterType::BINARY]);
        }
    }

    /** @return array<string,array<string,mixed>> */
    private function workspaceConnectionsMap(WorkspaceEntity $workspace): array
    {
        $rows = $this->db->fetchAllAssociative(
            'SELECT c.toolkit, c.connected_account_id, c.status, c.account_label, c.meta_json, c.updated_at,
                    TRIM(CONCAT(COALESCE(u.first_name, \'\'), \' \', COALESCE(u.last_name, \'\'))) AS connected_by_name
             FROM composio_connection c LEFT JOIN user u ON u.id = c.connected_by
             WHERE c.workspace_id = ?
             ORDER BY FIELD(c.status, \'active\', \'pending\', \'expired\', \'disconnected\'), c.updated_at DESC',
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
        ?UserEntity $by = null,
        ?string $conversationId = null,
        int $cost = 0,
    ): void {
        try {
            $summary = ['keys' => array_slice(array_keys($arguments), 0, 12)];
            $this->db->insert('composio_action_log', [
                'id' => Uuid::uuid7()->getBytes(),
                'workspace_id' => $workspace->getId()->getValue()->getBytes(),
                'webinar_id' => $webinarId !== null && Uuid::isValid($webinarId) ? Uuid::fromString($webinarId)->getBytes() : null,
                'user_id' => $by?->getId()->getValue()->getBytes(),
                'conversation_id' => $conversationId !== null && Uuid::isValid($conversationId) ? Uuid::fromString($conversationId)->getBytes() : null,
                'trigger_kind' => mb_substr($triggerKind, 0, 24),
                'toolkit' => mb_substr($toolkit, 0, 64),
                'tool_name' => mb_substr($toolName, 0, 128),
                'status' => $status,
                'duration_ms' => $durationMs,
                'cost_micro_usd' => max(0, $cost),
                'error_message' => $error === null ? null : mb_substr($error, 0, 500),
                'payload_summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                'created_at' => self::nowSql(),
            ], [
                'id' => ParameterType::BINARY,
                'workspace_id' => ParameterType::BINARY,
                'webinar_id' => ParameterType::BINARY,
                'user_id' => ParameterType::BINARY,
                'conversation_id' => ParameterType::BINARY,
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
