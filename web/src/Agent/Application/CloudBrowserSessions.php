<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\DemoBrowserClient;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Http\AddressGuard;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Infrastructure\Security\KeyEncryptionKeyProviderInterface;

/**
 * Lot 12, PR 12.1: Lifecycle & WrappedDek envelope encryption for Cloud Capture Web
 * browser sessions (`cloud_browser_session`). Zero passwords are ever persisted.
 */
final class CloudBrowserSessions
{
    public function __construct(
        private EntityManagerInterface $em,
        private KeyEncryptionKeyProviderInterface $kek,
        private DemoBrowserClient $browser,
        private PlanEntitlements $entitlements,
        private SecurityAuditTrail $audit,
    ) {
    }

    /** @return list<CloudBrowserSessionEntity> */
    public function listForWorkspace(WorkspaceEntity $workspace): array
    {
        return $this->em->getRepository(CloudBrowserSessionEntity::class)->findBy(
            ['workspace' => $workspace],
            ['createdAt' => 'DESC'],
            50,
        );
    }

    /** Finds the newest usable cloud session in `$workspace` matching `$domain` (or any active session if `$domain` is null). */
    public function findActiveForDomain(WorkspaceEntity $workspace, ?string $domain = null): ?CloudBrowserSessionEntity
    {
        $cleanDomain = $domain !== null ? strtolower(trim($domain)) : null;
        foreach ($this->listForWorkspace($workspace) as $session) {
            if (!$session->isUsable()) {
                continue;
            }
            if ($cleanDomain === null || $cleanDomain === '' || $session->getDomain() === $cleanDomain) {
                return $session;
            }
        }

        return null;
    }

    /**
     * Lot 12, PR 12.3 (Brief C13): Returns Cloud Capture Web entitlement + monthly discovery
     * quota status for a workspace (`standard` tier = 5 runs / 30 days; `pro`/`enterprise` = unlimited).
     *
     * @return array{tier:string,enabled:bool,discovery_mode:bool,monthly_limit:?int,monthly_used:int,remaining:?int}
     */
    public function quotaForWorkspace(WorkspaceEntity $workspace): array
    {
        $tier = $this->entitlements->tierOf($workspace);
        $enabled = $this->entitlements->enabled($workspace, PlanEntitlements::FEATURE_CLOUD_CAPTURE);
        $limit = $this->entitlements->cloudCaptureMonthlyQuota($workspace);

        $used = 0;
        if ($enabled && $limit !== null && $limit > 0) {
            try {
                $companies = array_values($this->audit->pseudonyms('workspace', 'workspace', (string) $workspace->getId()));
                if ($companies !== []) {
                    $since = (new \DateTimeImmutable('-30 days'))->format('Y-m-d H:i:s');
                    $count = $this->em->getConnection()->fetchOne(
                        "SELECT COUNT(*) FROM security_audit_log
                         WHERE event_type = 'cloud_capture.completed'
                           AND workspace_ref IN (:companies)
                           AND occurred_at >= :since",
                        [
                            'companies' => $companies,
                            'since' => $since,
                        ],
                        ['companies' => ArrayParameterType::STRING],
                    );
                    $used = max(0, (int) $count);
                }
            } catch (\Throwable) {
                $used = 0;
            }
        }

        return [
            'tier' => $tier,
            'enabled' => $enabled,
            'discovery_mode' => $enabled && $limit !== null && $limit > 0,
            'monthly_limit' => $limit,
            'monthly_used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit - $used),
        ];
    }

    /**
     * Starts a live human-login Chromium session in `demo-browser` for `targetUrl`.
     *
     * @return array{session:CloudBrowserSessionEntity,live:array<string,mixed>}
     */
    public function startLiveLogin(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $targetUrl,
        ?string $label = null,
    ): array {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_CLOUD_CAPTURE);

        $domain = self::extractDomain($targetUrl);
        $entity = new CloudBrowserSessionEntity($workspace, $user, $domain, $targetUrl, $label);

        $live = $this->browser->startSession([
            'target_url' => $targetUrl,
            'allowed_domains' => [$domain],
            'allow_auth_redirects' => true,
            'locale' => 'fr-FR',
        ]);

        $browserSessionId = (string) ($live['session_id'] ?? '');
        $streamToken = (string) ($live['stream_token'] ?? '');
        if ($browserSessionId === '' || $streamToken === '') {
            throw new RuntimeException('Le navigateur cloud n’a pas renvoyé d’identifiant de session valide.');
        }

        $entity->attachLiveSession($browserSessionId, $streamToken);
        $this->em->persist($entity);
        $this->em->flush();

        $this->audit->recordBestEffort(
            'cloud_browser_session.started',
            'success',
            'user',
            (string) $user->getId(),
            'cloud_browser_session',
            (string) $entity->getId(),
            (string) $workspace->getId(),
            ['domain' => $domain],
        );

        return ['session' => $entity, 'live' => $live];
    }

    /**
     * Forwards an interactive human login gesture to the live `demo-browser` session.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function interact(CloudBrowserSessionEntity $session, array $payload): array
    {
        $liveId = $session->getLiveBrowserSessionId();
        if ($liveId === null || $liveId === '') {
            throw new RuntimeException('Aucune session navigateur en direct n’est active.');
        }

        return $this->browser->action($liveId, $payload);
    }

    /**
     * Exports `storageState` from the live `demo-browser` session, encrypts it with
     * WrappedDek + workspace AAD, persists with 30-day TTL, and closes the live browser.
     */
    public function captureAndEncrypt(CloudBrowserSessionEntity $session, UserEntity $user): CloudBrowserSessionEntity
    {
        $liveId = $session->getLiveBrowserSessionId();
        if ($liveId === null || $liveId === '') {
            throw new RuntimeException('Aucune session navigateur en direct à enregistrer.');
        }

        $exported = $this->browser->exportStorageState($liveId);
        $storageState = is_array($exported['storage_state'] ?? null) ? $exported['storage_state'] : [];
        $cookieCount = isset($exported['cookie_count'])
            ? (int) $exported['cookie_count']
            : (is_array($storageState['cookies'] ?? null) ? count($storageState['cookies']) : 0);

        $this->encryptAndStore($session, $storageState, $cookieCount);
        $this->em->flush();

        $this->browser->closeSession($liveId);

        $this->audit->recordBestEffort(
            'cloud_browser_session.saved',
            'success',
            'user',
            (string) $user->getId(),
            'cloud_browser_session',
            (string) $session->getId(),
            (string) $session->getWorkspace()->getId(),
            ['domain' => $session->getDomain(), 'cookie_count' => $cookieCount],
        );

        return $session;
    }

    /**
     * Imports an authenticated browser `storageState` directly from the user's real Chrome
     * (via DemoBox Chrome Extension 1-click sync or workspace API), bypassing slow remote login.
     * Cookies & localStorage entries are strictly filtered to `$targetUrl`'s domain, encrypted
     * with WrappedDek + workspace AAD (30-day TTL), and never expose passwords.
     *
     * @param array<string,mixed> $rawState
     */
    public function importStorageState(
        WorkspaceEntity $workspace,
        UserEntity $user,
        string $targetUrl,
        array $rawState,
        ?string $label = null,
    ): CloudBrowserSessionEntity {
        $this->entitlements->assertEnabled($workspace, PlanEntitlements::FEATURE_CLOUD_CAPTURE);

        $domain = self::extractDomain($targetUrl);
        $sanitized = self::sanitizeImportedStorageState($rawState, $domain);
        $cookieCount = count($sanitized['cookies']);
        $originEntries = 0;
        foreach ($sanitized['origins'] as $origin) {
            $originEntries += count($origin['localStorage']);
        }
        if ($cookieCount === 0 && $originEntries === 0) {
            throw new InvalidArgumentException(
                "Aucun cookie ou état de session valide n’a été trouvé pour {$domain}. Vérifiez que vous êtes connecté dans cet onglet.",
            );
        }

        $entity = new CloudBrowserSessionEntity($workspace, $user, $domain, trim($targetUrl), $label);
        $this->encryptAndStore($entity, $sanitized, $cookieCount);
        $this->em->persist($entity);
        $this->em->flush();

        $this->audit->recordBestEffort(
            'cloud_browser_session.imported_from_chrome',
            'success',
            'user',
            (string) $user->getId(),
            'cloud_browser_session',
            (string) $entity->getId(),
            (string) $workspace->getId(),
            ['domain' => $domain, 'cookie_count' => $cookieCount, 'storage_keys' => $originEntries],
        );

        return $entity;
    }

    /**
     * Sanitizes a Playwright-format `storageState` array (`cookies` + `origins`) so ONLY state
     * scoped to `$targetDomain` is retained and total payload stays bounded.
     *
     * @param array<string,mixed> $rawState
     * @return array{cookies:list<array<string,mixed>>,origins:list<array{origin:string,localStorage:list<array{name:string,value:string}>}>}
     */
    public static function sanitizeImportedStorageState(array $rawState, string $targetDomain): array
    {
        $cleanDomain = strtolower(trim($targetDomain));
        $cookies = [];
        $rawCookies = is_array($rawState['cookies'] ?? null) ? $rawState['cookies'] : [];

        foreach ($rawCookies as $item) {
            if (!is_array($item) || count($cookies) >= 200) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $value = is_string($item['value'] ?? null) ? $item['value'] : '';
            $cookieDomain = strtolower(trim((string) ($item['domain'] ?? '')));
            if ($name === '' || mb_strlen($name) > 256 || strlen($value) > 16384 || $cookieDomain === '') {
                continue;
            }
            if (!self::cookieDomainMatchesTarget($cookieDomain, $cleanDomain)) {
                continue;
            }
            $path = is_string($item['path'] ?? null) && $item['path'] !== '' ? $item['path'] : '/';
            $sameSiteRaw = ucfirst(strtolower(trim((string) ($item['sameSite'] ?? 'Lax'))));
            $sameSite = match ($sameSiteRaw) {
                'Strict' => 'Strict',
                'None', 'No_restriction', 'No-restriction' => 'None',
                default => 'Lax',
            };
            $expires = isset($item['expires']) && is_numeric($item['expires']) ? (float) $item['expires'] : -1;

            $cookies[] = [
                'name' => $name,
                'value' => $value,
                'domain' => $cookieDomain,
                'path' => mb_substr($path, 0, 512),
                'expires' => $expires,
                'httpOnly' => (bool) ($item['httpOnly'] ?? false),
                'secure' => (bool) ($item['secure'] ?? true),
                'sameSite' => $sameSite,
            ];
        }

        $origins = [];
        $rawOrigins = is_array($rawState['origins'] ?? null) ? $rawState['origins'] : [];
        foreach ($rawOrigins as $originItem) {
            if (!is_array($originItem) || count($origins) >= 5) {
                continue;
            }
            $originUrl = trim((string) ($originItem['origin'] ?? ''));
            $originHost = strtolower((string) (parse_url($originUrl, PHP_URL_HOST) ?? ''));
            if ($originHost === '' || !self::cookieDomainMatchesTarget($originHost, $cleanDomain)) {
                continue;
            }
            $entries = [];
            $rawLs = is_array($originItem['localStorage'] ?? null) ? $originItem['localStorage'] : [];
            foreach ($rawLs as $kv) {
                if (!is_array($kv) || count($entries) >= 120) {
                    continue;
                }
                $k = is_string($kv['name'] ?? null) ? $kv['name'] : '';
                $v = is_string($kv['value'] ?? null) ? $kv['value'] : '';
                if ($k === '' || mb_strlen($k) > 256 || strlen($v) > 32768) {
                    continue;
                }
                $entries[] = ['name' => $k, 'value' => $v];
            }
            if ($entries !== []) {
                $origins[] = ['origin' => $originUrl, 'localStorage' => $entries];
            }
        }

        $encoded = json_encode(['cookies' => $cookies, 'origins' => $origins]);
        if (!is_string($encoded) || strlen($encoded) > 512 * 1024) {
            throw new InvalidArgumentException('L’état de session importé est trop volumineux (512 Ko max).');
        }

        return ['cookies' => $cookies, 'origins' => $origins];
    }

    /**
     * Verifies a cookie domain belongs to `$targetDomain` (exact match or valid registrable parent,
     * rejecting unrelated domains and bare TLDs like `.com`).
     */
    public static function cookieDomainMatchesTarget(string $cookieDomain, string $targetDomain): bool
    {
        $c = ltrim(strtolower(trim($cookieDomain)), '.');
        $t = ltrim(strtolower(trim($targetDomain)), '.');
        if ($c === '' || $t === '' || !str_contains($c, '.')) {
            return false;
        }
        if ($c === $t) {
            return true;
        }

        return str_ends_with($t, '.' . $c);
    }

    /**
     * Encrypts a Playwright `storageState` array at rest using a fresh 32-byte DEK
     * wrapped by `KeyEncryptionKeyProviderInterface` with workspace-bound AAD.
     *
     * @param array<string,mixed> $storageState
     */
    public function encryptAndStore(
        CloudBrowserSessionEntity $session,
        array $storageState,
        int $cookieCount = 0,
        int $ttlDays = CloudBrowserSessionEntity::DEFAULT_TTL_DAYS,
    ): void {
        $plaintext = json_encode($storageState, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $aad = self::aad($session);
        $dek = random_bytes(32);
        $dataNonce = random_bytes(24);
        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $dataNonce, $dek);
            $wrapped = $this->kek->wrapDek($dek, $aad, $this->kek->currentVersion());
        } finally {
            sodium_memzero($dek);
        }

        $session->storeEncryptedState($ciphertext, $dataNonce, $wrapped, $cookieCount, $ttlDays);
    }

    /**
     * Decrypts a usable session's `storageState` for injection into a fresh `demo-browser` worker.
     *
     * @return array<string,mixed>
     */
    public function decryptState(CloudBrowserSessionEntity $session): array
    {
        if (!$session->isUsable()) {
            throw new RuntimeException('Cette session web cloud a expiré ou a été révoquée.');
        }

        $wrapped = $session->getWrappedDek();
        $ct = $session->getStateCiphertextBytes();
        $nonce = $session->getStateNonceBytes();
        if ($wrapped === null || $ct === null || $nonce === null) {
            throw new RuntimeException('État de session chiffré manquant.');
        }

        $aad = self::aad($session);
        $dek = $this->kek->unwrapDek($wrapped, $aad);
        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ct, $aad, $nonce, $dek);
        } finally {
            sodium_memzero($dek);
        }

        if (!is_string($plaintext)) {
            throw new RuntimeException('Impossible de déchiffrer la session web cloud.');
        }

        $decoded = json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /** 1-click revocation: closes any live browser, wipes encrypted blobs, audits. */
    public function revoke(CloudBrowserSessionEntity $session, UserEntity $user): CloudBrowserSessionEntity
    {
        $liveId = $session->getLiveBrowserSessionId();
        $session->revoke();
        $this->em->flush();

        if ($liveId !== null && $liveId !== '') {
            $this->browser->closeSession($liveId);
        }

        $this->audit->recordBestEffort(
            'cloud_browser_session.revoked',
            'success',
            'user',
            (string) $user->getId(),
            'cloud_browser_session',
            (string) $session->getId(),
            (string) $session->getWorkspace()->getId(),
            ['domain' => $session->getDomain()],
        );

        return $session;
    }

    /**
     * Safe public view — NEVER exposes cookies or ciphertexts.
     * Direct real-time MJPEG/SSE URLs are ONLY included when `$includeLiveUrls` is true
     * (exclusively for the creator who opened the active live login session).
     *
     * @return array<string,mixed>
     */
    public static function view(CloudBrowserSessionEntity $session, bool $includeLiveUrls = false): array
    {
        $liveId = $session->getLiveBrowserSessionId();
        $liveToken = $session->getLiveStreamToken();
        $view = [
            'id' => (string) $session->getId(),
            'domain' => $session->getDomain(),
            'target_url' => $session->getTargetUrl(),
            'label' => $session->getLabel(),
            'status' => $session->getStatus(),
            'is_live' => $liveId !== null,
            'cookie_count' => $session->getCookieCount(),
            'expires_at' => $session->getExpiresAt()?->getTimestamp(),
            'last_used_at' => $session->getLastUsedAt()?->getTimestamp(),
            'revoked_at' => $session->getRevokedAt()?->getTimestamp(),
            'created_at' => $session->getCreatedAt()->getTimestamp(),
        ];

        if ($includeLiveUrls && $liveId !== null && $liveId !== '' && $liveToken !== null && $liveToken !== '') {
            $q = '?t=' . rawurlencode($liveToken);
            $view['stream_url'] = '/live-browser/stream/' . rawurlencode($liveId) . $q;
            $view['events_url'] = '/live-browser/events/' . rawurlencode($liveId) . $q;
            $view['frame_url'] = '/live-browser/frame/' . rawurlencode($liveId) . $q;
        }

        return $view;
    }

    public static function extractDomain(string $url): string
    {
        $trimmed = trim($url);
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Veuillez indiquer une adresse web valide (https://…).');
        }

        if (
            $host === 'localhost'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.local')
            || str_ends_with($host, '.internal')
            || AddressGuard::isReservedHost($host)
        ) {
            throw new InvalidArgumentException('Les adresses locales ou privées ne sont pas autorisées dans le navigateur cloud.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // The shared guard, not filter_var: it also refuses ::7f00:1, 64:ff9b::a9fe:a9fe and 100.64.0.0/10.
            $isPublic = AddressGuard::isPublicAddress($host);
            if (!$isPublic) {
                throw new InvalidArgumentException('Les adresses IP locales, privées ou de métadonnées ne sont pas autorisées.');
            }
        }

        return $host;
    }

    private static function aad(CloudBrowserSessionEntity $session): string
    {
        return 'cloud_browser_session:'
            . $session->getWorkspace()->getId()->getValue()->toString()
            . ':'
            . $session->getId()->getValue()->toString();
    }
}
