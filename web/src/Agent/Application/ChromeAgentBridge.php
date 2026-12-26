<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\ChromeAgentCommandEntity;
use Agent\Domain\Entities\ChromeAgentSessionEntity;
use Billing\Application\Services\PlanEntitlements;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceMembershipRepositoryInterface;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Bridge between DemoBox Creator Chat / Workspace UI and the creator's local Chrome extension
 * piloting tabs inside a dedicated orange "DemoBox" tab group (Claude-in-Chrome style).
 *
 * Security invariants:
 * - Strictly scoped to `(workspace_id, user_id)`: a creator can ONLY pilot their own Chrome.
 * - Requires creator/admin role (`LEARNER` rejected) and `FEATURE_CHROME_CAPTURE` entitlement.
 * - Strictly validates every action and URL (http/https only; blocks chrome://, file://, javascript:, data:, about:).
 * - A click, a text or a key is made on what `inspect` has shown before, and nowhere else (ChromeBrowserTool).
 * - Atomic command claim (`pending` -> `running`) prevents duplicate execution across concurrent heartbeats.
 */
final class ChromeAgentBridge
{
    public const ONLINE_TTL_SECONDS = 15;
    public const STALE_COMMAND_TTL_SECONDS = 90;
    public const DEFAULT_COMMAND_TIMEOUT_MS = 25_000;
    public const MAX_RESULT_BYTES = 262_144;
    /** The first extension that says what a gesture is about to touch. An older one only opens and reads. */
    public const GESTURES_SINCE = '1.3.0';
    private const MAX_TEXT = 8000;

    /** @var list<string> */
    public const ALLOWED_ACTIONS = [
        'inspect',
        'open_tab',
        'switch_tab',
        'list_tabs',
        'navigate',
        'read_page',
        'click',
        'type',
        'press_key',
        'scroll',
        'screenshot',
        'close_group',
    ];

    /** @var list<string> */
    public const SAFE_KEYS = [
        'Enter',
        'Escape',
        'Tab',
        'Backspace',
        'Delete',
        'Space',
        'ArrowUp',
        'ArrowDown',
        'ArrowLeft',
        'ArrowRight',
        'Home',
        'End',
        'PageUp',
        'PageDown',
    ];
    private const GESTURES = ['click', 'type', 'press_key'];
    /** They only move about in a page. */
    private const MOVES = ['Escape', 'Tab', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End', 'PageUp', 'PageDown'];

    /** @var list<string> */
    private const SENSITIVE_QUERY_KEYS = [
        'token',
        'access_token',
        'id_token',
        'refresh_token',
        'code',
        'key',
        'api_key',
        'apikey',
        'secret',
        'password',
        'passwd',
        'auth',
        'session',
        'sig',
        'signature',
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private PlanEntitlements $entitlements,
        private WorkspaceMembershipRepositoryInterface $memberships,
        private SecurityAuditTrail $audit,
    ) {
    }

    /**
     * Verifies plan entitlement (`chrome_capture`) and non-learner workspace membership.
     */
    public function assertCreatorAccess(WorkspaceEntity $workspace, UserEntity $user): void
    {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_CHROME_CAPTURE);

        $role = $this->memberships->roleOf($workspace, $user);
        if ($role === null || $role === WorkspaceMembershipRole::LEARNER) {
            throw new RuntimeException('Seul un créateur ou administrateur peut piloter son navigateur Chrome.');
        }
    }

    /**
     * Validates a target URL for local Chrome navigation (http/https only).
     */
    public static function validateTargetUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '' || strlen($trimmed) > 2048) {
            throw new InvalidArgumentException('Veuillez fournir une adresse web valide (https://…).');
        }

        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = trim((string) ($parts['host'] ?? ''));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Seules les adresses http:// et https:// sont autorisées dans le groupe Chrome DemoBox.');
        }

        return $trimmed;
    }

    /**
     * Strips sensitive query parameters (tokens, codes, secrets) from reported tab URLs.
     */
    public static function sanitizeTabUrl(string $rawUrl): string
    {
        $trimmed = trim($rawUrl);
        if ($trimmed === '') {
            return '';
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts)) {
            return mb_substr($trimmed, 0, 512);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '';
        }
        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            return '';
        }
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = (string) ($parts['path'] ?? '/');
        $query = '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $params);
            $safeParams = [];
            foreach ($params as $k => $v) {
                $lk = strtolower((string) $k);
                if (in_array($lk, self::SENSITIVE_QUERY_KEYS, true)) {
                    continue;
                }
                $safeParams[$k] = $v;
            }
            if ($safeParams !== []) {
                $query = '?' . http_build_query($safeParams);
            }
        }

        return mb_substr("{$scheme}://{$host}{$port}{$path}{$query}", 0, 1024);
    }

    /**
     * Normalizes & bounds the list of grouped tabs reported by the Chrome extension.
     *
     * @param array<mixed> $rawTabs
     * @return list<array{tab_id:int,title:string,url:string,host:string,active:bool,group_id:?int}>
     */
    public static function sanitizeTabs(array $rawTabs): array
    {
        $out = [];
        foreach ($rawTabs as $item) {
            if (!is_array($item) || count($out) >= 20) {
                continue;
            }
            $tabId = isset($item['tab_id']) && is_numeric($item['tab_id']) ? (int) $item['tab_id'] : 0;
            if ($tabId <= 0) {
                continue;
            }
            $cleanUrl = self::sanitizeTabUrl((string) ($item['url'] ?? ''));
            $host = strtolower((string) (parse_url($cleanUrl, PHP_URL_HOST) ?? ($item['host'] ?? '')));
            $title = mb_substr(trim((string) ($item['title'] ?? '')), 0, 140);
            $groupId = isset($item['group_id']) && is_numeric($item['group_id']) ? (int) $item['group_id'] : null;

            $out[] = [
                'tab_id' => $tabId,
                'title' => $title !== '' ? $title : ($host !== '' ? $host : 'Onglet'),
                'url' => $cleanUrl,
                'host' => mb_substr($host, 0, 255),
                'active' => (bool) ($item['active'] ?? false),
                'group_id' => $groupId,
            ];
        }

        return $out;
    }

    /**
     * Whether a gesture may send, tick, delete: it is looked at before.
     *
     * @param array<string,mixed> $payload
     */
    public static function isLookedAt(string $action, array $payload): bool
    {
        return in_array($action, self::GESTURES, true) && !($action === 'press_key' && in_array($payload['key'] ?? 'Enter', self::MOVES, true));
    }

    /**
     * Validates and normalizes a Chrome Agent action + payload.
     *
     * @param array<string,mixed> $rawPayload
     * @return array<string,mixed>
     */
    public static function validateAction(string $action, array $rawPayload = []): array
    {
        $cleanAction = strtolower(trim($action));
        if (!in_array($cleanAction, self::ALLOWED_ACTIONS, true)) {
            throw new InvalidArgumentException("Action Chrome non autorisée : {$cleanAction}.");
        }

        if ($cleanAction === 'inspect') {
            $gesture = (string) ($rawPayload['gesture'] ?? '');
            if (!in_array($gesture, self::GESTURES, true)) {
                throw new InvalidArgumentException('Précisez le geste à regarder : click, type ou press_key.');
            }

            return ['gesture' => $gesture] + array_diff_key(self::validateAction($gesture, ['target' => Uuid::NIL, 'seen' => str_repeat('0', 64)] + $rawPayload), ['target' => 1, 'seen' => 1]);
        }

        $payload = [];
        if (isset($rawPayload['tab_id']) && is_numeric($rawPayload['tab_id']) && (int) $rawPayload['tab_id'] > 0) {
            $payload['tab_id'] = (int) $rawPayload['tab_id'];
        }
        if (self::isLookedAt($cleanAction, $rawPayload)) {
            [$target, $seen] = [$rawPayload['target'] ?? null, $rawPayload['seen'] ?? null];
            if (!is_string($target) || !Uuid::isValid($target) || !is_string($seen) || preg_match('/\A[0-9a-f]{64}\z/', $seen) !== 1) {
                throw new InvalidArgumentException('Ce geste doit d’abord être regardé (inspect).');
            }
            $payload += ['target' => $target, 'seen' => $seen];
        }

        switch ($cleanAction) {
            case 'open_tab':
                $payload['url'] = self::validateTargetUrl((string) ($rawPayload['url'] ?? ''));
                $payload['active'] = !array_key_exists('active', $rawPayload) || (bool) $rawPayload['active'];
                break;

            case 'navigate':
                $payload['url'] = self::validateTargetUrl((string) ($rawPayload['url'] ?? ''));
                break;

            case 'switch_tab':
                if (!isset($payload['tab_id'])) {
                    throw new InvalidArgumentException('Le paramètre tab_id est requis pour changer d’onglet.');
                }
                break;

            case 'click':
                if (isset($rawPayload['element_id']) && is_numeric($rawPayload['element_id']) && (int) $rawPayload['element_id'] > 0) {
                    $payload['element_id'] = (int) $rawPayload['element_id'];
                }
                if (is_string($rawPayload['selector'] ?? null) && trim($rawPayload['selector']) !== '') {
                    $payload['selector'] = mb_substr(trim($rawPayload['selector']), 0, 300);
                }
                if (is_string($rawPayload['text'] ?? null) && trim($rawPayload['text']) !== '') {
                    $payload['text'] = mb_substr(trim($rawPayload['text']), 0, 200);
                }
                if (isset($rawPayload['x'], $rawPayload['y']) && is_numeric($rawPayload['x']) && is_numeric($rawPayload['y'])) {
                    $payload['x'] = max(0, min(8000, (int) round((float) $rawPayload['x'])));
                    $payload['y'] = max(0, min(8000, (int) round((float) $rawPayload['y'])));
                }
                if (
                    !isset($payload['element_id'])
                    && !isset($payload['selector'])
                    && !isset($payload['text'])
                    && !isset($payload['x'])
                ) {
                    throw new InvalidArgumentException('Précisez element_id, selector, text ou des coordonnées x/y pour cliquer.');
                }
                break;

            case 'type':
                $text = is_string($rawPayload['text'] ?? null) ? $rawPayload['text'] : '';
                if ($text === '') {
                    throw new InvalidArgumentException('Le texte à saisir ne peut pas être vide.');
                }
                if (mb_strlen($text) > self::MAX_TEXT) {
                    throw new InvalidArgumentException('Ce texte est trop long pour être écrit en une fois (' . self::MAX_TEXT . ' caractères au plus). Écrivez-le en plusieurs fois, la suite avec clear à false.');
                }
                $payload['text'] = $text;
                if (isset($rawPayload['element_id']) && is_numeric($rawPayload['element_id']) && (int) $rawPayload['element_id'] > 0) {
                    $payload['element_id'] = (int) $rawPayload['element_id'];
                }
                if (is_string($rawPayload['selector'] ?? null) && trim($rawPayload['selector']) !== '') {
                    $payload['selector'] = mb_substr(trim($rawPayload['selector']), 0, 300);
                }
                $payload['clear'] = !array_key_exists('clear', $rawPayload) || (bool) $rawPayload['clear'];
                $payload['submit'] = (bool) ($rawPayload['submit'] ?? false);
                break;

            case 'press_key':
                $key = (string) ($rawPayload['key'] ?? 'Enter');
                // A space is a key too: trimmed away, it was taken for Enter.
                $key = $key === ' ' ? 'Space' : (trim($key) ?: 'Enter');
                if (!in_array($key, self::SAFE_KEYS, true)) {
                    throw new InvalidArgumentException("Touche non autorisée : {$key}.");
                }
                $payload['key'] = $key;
                break;

            case 'scroll':
                $dx = isset($rawPayload['delta_x']) && is_numeric($rawPayload['delta_x']) ? (int) $rawPayload['delta_x'] : 0;
                $dy = isset($rawPayload['delta_y']) && is_numeric($rawPayload['delta_y']) ? (int) $rawPayload['delta_y'] : 0;
                $direction = strtolower(trim((string) ($rawPayload['direction'] ?? '')));
                if (in_array($direction, ['up', 'down', 'top', 'bottom'], true)) {
                    $payload['direction'] = $direction;
                }
                $payload['delta_x'] = max(-3000, min(3000, $dx));
                $payload['delta_y'] = max(-3000, min(3000, $dy === 0 && !isset($payload['direction']) ? 520 : $dy));
                break;

            case 'list_tabs':
            case 'read_page':
            case 'screenshot':
            case 'close_group':
                break;
        }

        return $payload;
    }

    /**
     * Bounds and strips oversized/unsafe result payloads returned by the extension.
     *
     * @param array<string,mixed> $rawResult
     * @return array<string,mixed>
     */
    public static function sanitizeResult(array $rawResult): array
    {
        if (isset($rawResult['tabs']) && is_array($rawResult['tabs'])) {
            $rawResult['tabs'] = self::sanitizeTabs($rawResult['tabs']);
        }
        if (isset($rawResult['url']) && is_string($rawResult['url'])) {
            $rawResult['url'] = self::sanitizeTabUrl($rawResult['url']);
        }
        if (isset($rawResult['text_excerpt']) && is_string($rawResult['text_excerpt'])) {
            $rawResult['text_excerpt'] = mb_substr($rawResult['text_excerpt'], 0, 6000);
        }

        $encoded = json_encode($rawResult);
        if (!is_string($encoded) || strlen($encoded) <= self::MAX_RESULT_BYTES) {
            return $rawResult;
        }

        // If a screenshot data URL pushed the payload over limit, drop the screenshot cleanly.
        unset($rawResult['screenshot_base64'], $rawResult['screenshot_data_url']);
        $rawResult['truncated'] = true;

        return $rawResult;
    }

    /**
     * Called by the Chrome extension heartbeat loop: updates presence & grouped tabs,
     * expires stale commands, and atomically claims the next pending command if online.
     *
     * @param array<mixed> $rawTabs
     * @return array{session:array<string,mixed>,command:?array<string,mixed>}
     */
    public function heartbeat(
        WorkspaceEntity $workspace,
        UserEntity $user,
        array $rawTabs = [],
        string $status = ChromeAgentSessionEntity::STATUS_ONLINE,
        ?string $label = null,
        ?string $tabGroupTitle = null,
        ?string $extensionVersion = null,
    ): array {
        $this->assertCreatorAccess($workspace, $user);

        $tabs = self::sanitizeTabs($rawTabs);
        $session = $this->findSession($workspace, $user);
        if ($session === null) {
            $session = new ChromeAgentSessionEntity($workspace, $user, $label);
            $this->em->persist($session);
        }
        $session->touchHeartbeat($tabs, $status, $label, $tabGroupTitle, $extensionVersion);
        $this->em->flush();

        $this->expireStaleCommands($session);

        $claimed = null;
        if ($session->getStatus() === ChromeAgentSessionEntity::STATUS_ONLINE) {
            $claimed = $this->claimNextPendingCommand($session);
        }

        return [
            'session' => self::viewSession($session),
            'command' => $claimed !== null ? self::viewCommand($claimed) : null,
        ];
    }

    /**
     * Stores the execution result of a command completed by the creator's Chrome extension.
     *
     * @param array<string,mixed> $rawResult
     * @return array<string,mixed>
     */
    public function completeCommand(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $commandId,
        bool $ok,
        array $rawResult = [],
        ?string $error = null,
    ): array {
        $this->assertCreatorAccess($workspace, $user);

        $cmd = $this->em->find(ChromeAgentCommandEntity::class, new Id($commandId));
        if (
            !$cmd instanceof ChromeAgentCommandEntity
            || !$cmd->getWorkspace()->getId()->equals($workspace->getId())
            || !$cmd->getUser()->getId()->equals($user->getId())
        ) {
            throw new RuntimeException('Commande Chrome introuvable ou non autorisée.');
        }

        $result = self::sanitizeResult($rawResult);
        $cmd->complete($ok, $result, $error);

        if (isset($result['tabs']) && is_array($result['tabs'])) {
            $cmd->getSession()->updateActiveTabs(self::sanitizeTabs($result['tabs']));
        }
        $this->em->flush();

        return self::viewCommand($cmd);
    }

    /**
     * Enqueues a validated command for the creator's own online Chrome session.
     *
     * @param array<string,mixed> $rawPayload
     */
    public function enqueueCommand(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $action,
        array $rawPayload = [],
        bool $requireOnline = true,
    ): ChromeAgentCommandEntity {
        $this->assertCreatorAccess($workspace, $user);

        $cleanAction = strtolower(trim($action));
        $payload = self::validateAction($cleanAction, $rawPayload);

        $session = $this->findSession($workspace, $user);
        if ($requireOnline && ($session === null || !$session->isOnline(self::ONLINE_TTL_SECONDS))) {
            throw new RuntimeException(
                'Votre extension Chrome DemoBox n’est pas connectée en mode « Agent dans Chrome ». '
                . 'Ouvrez le panneau latéral de l’extension Chrome et activez « Agent dans Chrome (onglets groupés) ».',
            );
        }
        if ($session === null) {
            throw new RuntimeException('Aucune session Chrome détectée pour ce compte.');
        }
        if (self::isOutdated($session) && ($cleanAction === 'inspect' || in_array($cleanAction, self::GESTURES, true))) {
            throw new RuntimeException('L’extension DemoBox installée dans Chrome est trop ancienne pour cliquer ou écrire. Le créateur télécharge la nouvelle dans Postes, « Agent dans Chrome », puis la remplace dans chrome://extensions. En attendant, les pages peuvent être ouvertes et lues.');
        }

        $cmd = new ChromeAgentCommandEntity($session, $cleanAction, $payload);
        $this->em->persist($cmd);
        $this->em->flush();

        $this->audit->recordBestEffort(
            'chrome_agent.command_enqueued',
            'success',
            'user',
            (string) $user->getId(),
            'chrome_agent_command',
            (string) $cmd->getId(),
            (string) $workspace->getId(),
            ['action' => $cleanAction],
        );

        return $cmd;
    }

    /**
     * Enqueues a command and waits cleanly (DB polling) until the Chrome extension completes it
     * or `$timeoutMs` elapses.
     *
     * @param array<string,mixed> $rawPayload
     * @return array<string,mixed>
     */
    public function dispatchAndWait(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $action,
        array $rawPayload = [],
        int $timeoutMs = self::DEFAULT_COMMAND_TIMEOUT_MS,
    ): array {
        $cmd = $this->enqueueCommand($workspace, $user, $action, $rawPayload, true);
        $cmdBytes = $cmd->getId()->getValue()->getBytes();
        $deadline = microtime(true) + max(1000, min(45_000, $timeoutMs)) / 1000.0;
        $conn = $this->em->getConnection();

        while (microtime(true) < $deadline) {
            $row = $conn->fetchAssociative(
                'SELECT status, result_json, error, completed_at FROM chrome_agent_command WHERE id = :id',
                ['id' => $cmdBytes],
            );
            if (is_array($row)) {
                $st = (string) ($row['status'] ?? '');
                if ($st === ChromeAgentCommandEntity::STATUS_COMPLETED || $st === ChromeAgentCommandEntity::STATUS_FAILED) {
                    $decoded = is_string($row['result_json'] ?? null)
                        ? json_decode($row['result_json'], true)
                        : ($row['result_json'] ?? []);

                    return [
                        'ok' => $st === ChromeAgentCommandEntity::STATUS_COMPLETED,
                        'command_id' => (string) $cmd->getId(),
                        'action' => $cmd->getAction(),
                        'status' => $st,
                        'result' => is_array($decoded) ? $decoded : [],
                        'error' => is_string($row['error'] ?? null) ? $row['error'] : null,
                    ];
                }
            }
            usleep(180_000);
        }

        $reason = 'Délai dépassé : votre extension Chrome n’a pas répondu à temps. Vérifiez que Chrome est ouvert avec le mode « Agent dans Chrome » activé.';
        $close = static fn(string $from, string $why): int|string => $conn->executeStatement(
            'UPDATE chrome_agent_command SET status = :st, error = :err, completed_at = :now WHERE id = :id AND status = :from',
            [
                'st' => ChromeAgentCommandEntity::STATUS_TIMEOUT,
                'err' => $why,
                'now' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                'id' => $cmdBytes,
                'from' => $from,
            ],
        );
        // Not taken: it never will be. Taken, it may well have been done.
        if ($close(ChromeAgentCommandEntity::STATUS_PENDING, $reason) === 0) {
            $reason = 'Chrome a reçu cette action et n’a pas répondu à temps : elle a peut-être été faite. Relisez la page avant de recommencer.';
            $close(ChromeAgentCommandEntity::STATUS_RUNNING, $reason);
        }

        return [
            'ok' => false,
            'command_id' => (string) $cmd->getId(),
            'action' => $cmd->getAction(),
            'status' => ChromeAgentCommandEntity::STATUS_TIMEOUT,
            'result' => [],
            'error' => $reason,
        ];
    }

    /**
     * Returns live Chrome Agent status, grouped tabs, and recent command history for the creator.
     *
     * @return array<string,mixed>
     */
    public function statusFor(WorkspaceEntity $workspace, UserEntity $user): array
    {
        $enabled = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_CHROME_CAPTURE);
        $session = $this->findSession($workspace, $user);
        if ($session === null) {
            return [
                'enabled' => $enabled,
                'connected' => false,
                'session' => null,
                'tabs' => [],
                'recent_commands' => [],
            ];
        }

        $recent = $this->em->getRepository(ChromeAgentCommandEntity::class)->findBy(
            ['session' => $session],
            ['createdAt' => 'DESC'],
            8,
        );

        return [
            'enabled' => $enabled,
            'connected' => $session->isOnline(self::ONLINE_TTL_SECONDS),
            'outdated' => self::isOutdated($session),
            'session' => self::viewSession($session),
            'tabs' => $session->getActiveTabs(),
            'recent_commands' => array_map([self::class, 'viewCommand'], $recent),
        ];
    }

    /** @return array<string,mixed> */
    public static function viewSession(ChromeAgentSessionEntity $session): array
    {
        return [
            'id' => (string) $session->getId(),
            'label' => $session->getLabel(),
            'status' => $session->getStatus(),
            'connected' => $session->isOnline(self::ONLINE_TTL_SECONDS),
            'tab_group_title' => $session->getTabGroupTitle(),
            'tabs' => $session->getActiveTabs(),
            'tabs_count' => count($session->getActiveTabs()),
            'extension_version' => $session->getExtensionVersion(),
            'last_seen_at' => $session->getLastSeenAt()->getTimestamp(),
        ];
    }

    /** @return array<string,mixed> */
    public static function viewCommand(ChromeAgentCommandEntity $cmd): array
    {
        return [
            'id' => (string) $cmd->getId(),
            'action' => $cmd->getAction(),
            'payload' => $cmd->getPayload(),
            'status' => $cmd->getStatus(),
            'result' => $cmd->getResult(),
            'error' => $cmd->getError(),
            'created_at' => $cmd->getCreatedAt()->getTimestamp(),
            'started_at' => $cmd->getStartedAt()?->getTimestamp(),
            'completed_at' => $cmd->getCompletedAt()?->getTimestamp(),
        ];
    }

    private static function isOutdated(ChromeAgentSessionEntity $session): bool
    {
        return version_compare($session->getExtensionVersion() ?? '0', self::GESTURES_SINCE, '<');
    }

    private function findSession(WorkspaceEntity $workspace, UserEntity $user): ?ChromeAgentSessionEntity
    {
        return $this->em->getRepository(ChromeAgentSessionEntity::class)->findOneBy([
            'workspace' => $workspace,
            'user' => $user,
        ]);
    }

    private function expireStaleCommands(ChromeAgentSessionEntity $session): void
    {
        $cutoff = (new DateTimeImmutable('-' . self::STALE_COMMAND_TTL_SECONDS . ' seconds'))->format('Y-m-d H:i:s');
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $this->em->getConnection()->executeStatement(
            'UPDATE chrome_agent_command'
            . ' SET status = :to, error = :err, completed_at = :now'
            . ' WHERE session_id = :sid AND status IN (:p, :r) AND created_at < :cutoff',
            [
                'to' => ChromeAgentCommandEntity::STATUS_TIMEOUT,
                'err' => 'Commande expirée.',
                'now' => $now,
                'sid' => $session->getId()->getValue()->getBytes(),
                'p' => ChromeAgentCommandEntity::STATUS_PENDING,
                'r' => ChromeAgentCommandEntity::STATUS_RUNNING,
                'cutoff' => $cutoff,
            ],
        );
    }

    private function claimNextPendingCommand(ChromeAgentSessionEntity $session): ?ChromeAgentCommandEntity
    {
        $conn = $this->em->getConnection();
        $row = $conn->fetchAssociative(
            'SELECT id FROM chrome_agent_command'
            . ' WHERE session_id = :sid AND status = :pending'
            . ' ORDER BY created_at ASC LIMIT 1',
            [
                'sid' => $session->getId()->getValue()->getBytes(),
                'pending' => ChromeAgentCommandEntity::STATUS_PENDING,
            ],
        );
        if (!is_array($row) || !is_string($row['id'] ?? null)) {
            return null;
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $affected = $conn->executeStatement(
            'UPDATE chrome_agent_command'
            . ' SET status = :running, started_at = :now'
            . ' WHERE id = :id AND status = :pending',
            [
                'running' => ChromeAgentCommandEntity::STATUS_RUNNING,
                'now' => $now,
                'id' => $row['id'],
                'pending' => ChromeAgentCommandEntity::STATUS_PENDING,
            ],
        );
        if ($affected !== 1) {
            return null;
        }

        $uuid = Uuid::fromBytes($row['id'])->toString();
        $entity = $this->em->find(ChromeAgentCommandEntity::class, new Id($uuid));
        if ($entity instanceof ChromeAgentCommandEntity) {
            $this->em->refresh($entity);
            return $entity;
        }

        return null;
    }
}
