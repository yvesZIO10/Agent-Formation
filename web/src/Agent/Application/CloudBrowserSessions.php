<?php

declare(strict_types=1);

namespace Agent\Application;

use Agent\Domain\Entities\CloudBrowserSessionEntity;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Learning\Application\DemoBrowserClient;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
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

    /** @return array<string,mixed> Safe public view — NEVER exposes cookies, tokens or ciphertexts. */
    public static function view(CloudBrowserSessionEntity $session): array
    {
        return [
            'id' => (string) $session->getId(),
            'domain' => $session->getDomain(),
            'target_url' => $session->getTargetUrl(),
            'label' => $session->getLabel(),
            'status' => $session->getStatus(),
            'is_live' => $session->getLiveBrowserSessionId() !== null,
            'cookie_count' => $session->getCookieCount(),
            'expires_at' => $session->getExpiresAt()?->getTimestamp(),
            'last_used_at' => $session->getLastUsedAt()?->getTimestamp(),
            'revoked_at' => $session->getRevokedAt()?->getTimestamp(),
            'created_at' => $session->getCreatedAt()->getTimestamp(),
        ];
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
        ) {
            throw new InvalidArgumentException('Les adresses locales ou privées ne sont pas autorisées dans le navigateur cloud.');
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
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
