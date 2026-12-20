<?php

declare(strict_types=1);

namespace User\Application\Services;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Crypto\EncrypterInterface;
use Throwable;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\InvalidPasswordException;
use User\Domain\ValueObjects\Password;

/**
 * Lot 11, PR 11.1 : Native TOTP two-factor authentication lifecycle.
 *
 * - Secrets are encrypted at rest with `EncrypterInterface` bound to `user_totp:{user_id}` AAD.
 * - Replay protection rejects any TOTP step `<= last_used_step` inside a row lock.
 * - 8 single-use recovery codes are stored only as HMAC-SHA256 hashes.
 * - Short-lived (5 min) login challenge tokens carry `purpose = 'totp_challenge'` so
 *   `UserJwt::createFromJwtString()` can never accept them as session cookies.
 * - Every code check counts the wrong ones per account; past the hourly cap
 *   even the right code is refused until the window passes.
 * - An active secret is never replaced by a session alone: turning 2FA off
 *   (password + code) comes first.
 */
final class TwoFactorService
{
    public const CHALLENGE_PURPOSE = 'totp_challenge';
    public const CHALLENGE_TTL = 300;
    public const RECOVERY_CODE_COUNT = 8;

    private const ALREADY_ENABLED = 'La double authentification est déjà activée : désactivez-la avant d’en configurer une nouvelle.';

    public function __construct(
        private EntityManagerInterface $em,
        private EncrypterInterface $encrypter,
        private AuthenticationRateLimiter $rateLimiter,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    /** @return array{enabled:bool,enabled_at:?string,recovery_codes_remaining:int,available:bool} */
    public function status(UserEntity $user): array
    {
        $bytes = $this->userBytes($user);
        $db = $this->db();
        $row = $db->fetchAssociative(
            'SELECT enabled, enabled_at FROM user_totp WHERE user_id = ?',
            [$bytes],
            [ParameterType::BINARY],
        );
        $enabled = $row !== false && (bool) $row['enabled'];
        $remaining = 0;
        if ($enabled) {
            $remaining = (int) $db->fetchOne(
                'SELECT COUNT(*) FROM user_totp_recovery_code WHERE user_id = ? AND used_at IS NULL',
                [$bytes],
                [ParameterType::BINARY],
            );
        }

        return [
            'enabled' => $enabled,
            'enabled_at' => $enabled && is_string($row['enabled_at'] ?? null) ? $row['enabled_at'] : null,
            'recovery_codes_remaining' => $remaining,
            'available' => $this->encrypter->isAvailable(),
        ];
    }

    public function isEnabled(UserEntity $user): bool
    {
        $val = $this->db()->fetchOne(
            'SELECT enabled FROM user_totp WHERE user_id = ?',
            [$this->userBytes($user)],
            [ParameterType::BINARY],
        );

        return (bool) $val;
    }

    /**
     * Starts (or restarts) TOTP enrollment, which takes effect once the user confirms
     * possession with a valid 6-digit code. Refused while 2FA is on: a session alone
     * must not swap the active secret, disabling it (password + code) comes first.
     *
     * @return array{secret:string,otpauth_uri:string}
     */
    public function beginSetup(UserEntity $user): array
    {
        if (!$this->encrypter->isAvailable()) {
            throw new RuntimeException('Le chiffrement de la plateforme n’est pas configuré.');
        }
        if ($this->isEnabled($user)) {
            throw new InvalidArgumentException(self::ALREADY_ENABLED);
        }

        $secret = TotpCodec::generateSecret();
        $encrypted = $this->encrypter->encrypt($secret, $this->aad($user));
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $bytes = $this->userBytes($user);

        $this->db()->executeStatement(
            'INSERT INTO user_totp (user_id, secret_enc, pending_secret_enc, enabled, enabled_at, last_used_step, updated_at)'
                . ' VALUES (?, NULL, ?, 0, NULL, NULL, ?)'
                . ' ON DUPLICATE KEY UPDATE pending_secret_enc = VALUES(pending_secret_enc), updated_at = VALUES(updated_at)',
            [$bytes, $encrypted, $now],
            [ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
        );

        return [
            'secret' => $secret,
            'otpauth_uri' => TotpCodec::provisioningUri($secret, $user->getEmail()->value, 'DemoBox'),
        ];
    }

    /**
     * Confirms a pending setup using a live 6-digit TOTP code and returns 8 single-use recovery codes (shown once).
     *
     * @return array{enabled:bool,recovery_codes:list<string>}
     */
    public function confirmSetup(UserEntity $user, string $code, ?int $timestamp = null): array
    {
        $bytes = $this->userBytes($user);
        $db = $this->db();

        $codes = $db->transactional(function () use ($db, $bytes, $user, $code, $timestamp): array {
            $row = $db->fetchAssociative(
                'SELECT pending_secret_enc, enabled FROM user_totp WHERE user_id = ? FOR UPDATE',
                [$bytes],
                [ParameterType::BINARY],
            );
            if ($row !== false && (bool) $row['enabled']) {
                throw new InvalidArgumentException(self::ALREADY_ENABLED);
            }
            if ($row === false || !is_string($row['pending_secret_enc'] ?? null) || $row['pending_secret_enc'] === '') {
                throw new InvalidArgumentException('Aucune configuration 2FA en attente. Relancez l’activation.');
            }
            $secret = $this->encrypter->decrypt($row['pending_secret_enc'], $this->aad($user));
            $step = TotpCodec::verify($secret, $code, $timestamp);
            if ($step === null) {
                throw new InvalidArgumentException('Code de vérification invalide ou expiré.');
            }

            $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
            $db->executeStatement(
                'UPDATE user_totp SET secret_enc = pending_secret_enc, pending_secret_enc = NULL,'
                    . ' enabled = 1, enabled_at = ?, last_used_step = ?, updated_at = ? WHERE user_id = ?',
                [$now, $step, $now, $bytes],
                [ParameterType::STRING, ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY],
            );

            return $this->replaceRecoveryCodes($db, $bytes, $now);
        });

        $this->audit($user, 'account.totp.enabled', 'success');

        return [
            'enabled' => true,
            'recovery_codes' => $codes,
        ];
    }

    /**
     * Verifies a 6-digit TOTP code (with replay protection) OR a single-use recovery code.
     * Returns `'totp'`, `'recovery_code'`, or `null` when invalid or while the
     * account is locked after too many wrong codes ({@see lockedFor()}).
     */
    public function verifyForLogin(UserEntity $user, string $code, ?int $timestamp = null): ?string
    {
        $userId = (string) $user->getId()->getValue();
        if ($this->rateLimiter->twoFactorLockedFor($userId) > 0) {
            return null;
        }

        $method = $this->verifyCode($user, $code, $timestamp);
        if ($method === null) {
            $this->rateLimiter->recordTwoFactorFailure($userId);
        }

        return $method;
    }

    /** Seconds before this account may try a 2FA code again, 0 when it may. */
    public function lockedFor(UserEntity $user): int
    {
        return $this->rateLimiter->twoFactorLockedFor((string) $user->getId()->getValue());
    }

    private function verifyCode(UserEntity $user, string $code, ?int $timestamp): ?string
    {
        $bytes = $this->userBytes($user);
        $db = $this->db();

        return $db->transactional(function () use ($db, $bytes, $user, $code, $timestamp): ?string {
            $row = $db->fetchAssociative(
                'SELECT secret_enc, enabled, last_used_step FROM user_totp WHERE user_id = ? FOR UPDATE',
                [$bytes],
                [ParameterType::BINARY],
            );
            if ($row === false || !(bool) $row['enabled'] || !is_string($row['secret_enc'] ?? null)) {
                return null;
            }

            $secret = $this->encrypter->decrypt($row['secret_enc'], $this->aad($user));
            $lastStep = $row['last_used_step'] === null ? null : (int) $row['last_used_step'];
            $step = TotpCodec::verify($secret, $code, $timestamp, TotpCodec::WINDOW, $lastStep);
            if ($step !== null) {
                $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
                $db->executeStatement(
                    'UPDATE user_totp SET last_used_step = ?, updated_at = ? WHERE user_id = ?',
                    [$step, $now, $bytes],
                    [ParameterType::INTEGER, ParameterType::STRING, ParameterType::BINARY],
                );

                return 'totp';
            }

            if ($this->consumeRecoveryCode($db, $bytes, $code)) {
                return 'recovery_code';
            }

            return null;
        });
    }

    /**
     * Regenerates 8 fresh recovery codes after verifying the user's password (when set)
     * AND a valid TOTP or recovery code, as turning 2FA off does.
     *
     * @return list<string>
     */
    public function regenerateRecoveryCodes(UserEntity $user, ?string $password, string $code, ?int $timestamp = null): array
    {
        $this->assertCurrentPassword($user, $password);
        if ($this->verifyForLogin($user, $code, $timestamp) === null) {
            throw new InvalidArgumentException('Code de vérification ou code de secours invalide.');
        }

        $bytes = $this->userBytes($user);
        $db = $this->db();
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $codes = $db->transactional(fn (): array => $this->replaceRecoveryCodes($db, $bytes, $now));

        $this->audit($user, 'account.totp.recovery_regenerated', 'success');

        return $codes;
    }

    /** Disables 2FA after verifying the user's password (when set) AND a valid TOTP or recovery code. */
    public function disable(UserEntity $user, ?string $password, string $code, ?int $timestamp = null): void
    {
        $this->assertCurrentPassword($user, $password);

        $method = $this->verifyForLogin($user, $code, $timestamp);
        if ($method === null) {
            throw new InvalidArgumentException('Code de vérification ou code de secours invalide.');
        }

        $bytes = $this->userBytes($user);
        $db = $this->db();
        $db->transactional(static function () use ($db, $bytes): void {
            $db->executeStatement('DELETE FROM user_totp_recovery_code WHERE user_id = ?', [$bytes], [ParameterType::BINARY]);
            $db->executeStatement('DELETE FROM user_totp WHERE user_id = ?', [$bytes], [ParameterType::BINARY]);
        });

        $this->audit($user, 'account.totp.disabled', 'success', ['verified_with' => $method]);
    }

    /** Signs a short-lived challenge token proving primary authentication succeeded. */
    public function issueChallenge(UserEntity $user, bool $rememberMe, string $primaryMethod = 'password'): string
    {
        $now = time();
        $payload = [
            'purpose' => self::CHALLENGE_PURPOSE,
            'sub' => (string) $user->getId()->getValue(),
            'sv' => $user->getSessionVersion(),
            'rem' => $rememberMe,
            'pm' => $primaryMethod,
            'jti' => Uuid::uuid4()->toString(),
            'iat' => $now,
            'exp' => $now + self::CHALLENGE_TTL,
        ];

        return JWT::encode($payload, $this->jwtKey(), 'HS256');
    }

    /**
     * Validates a login challenge token and returns its claims, or null when invalid/expired.
     *
     * @return array{user_id:string,sv:int,remember:bool,primary_method:string,jti:string}|null
     */
    public function verifyChallenge(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $leeway = JWT::$leeway;
        JWT::$leeway = max($leeway, 30);
        try {
            $payload = JWT::decode($token, new Key($this->jwtKey(), 'HS256'));
        } catch (Throwable) {
            return null;
        } finally {
            JWT::$leeway = $leeway;
        }

        if (
            ($payload->purpose ?? null) !== self::CHALLENGE_PURPOSE
            || !is_string($payload->sub ?? null)
            || !Uuid::isValid($payload->sub)
            || !is_numeric($payload->sv ?? null)
            || !is_string($payload->jti ?? null)
        ) {
            return null;
        }

        return [
            'user_id' => $payload->sub,
            'sv' => (int) $payload->sv,
            'remember' => (bool) ($payload->rem ?? false),
            'primary_method' => is_string($payload->pm ?? null) ? $payload->pm : 'password',
            'jti' => $payload->jti,
        ];
    }

    /** @throws InvalidArgumentException when the account has a password and this is not it */
    private function assertCurrentPassword(UserEntity $user, ?string $password): void
    {
        if (!$user->hasPassword()) {
            return;
        }
        if (!is_string($password) || $password === '') {
            throw new InvalidArgumentException('Mot de passe actuel incorrect.');
        }
        try {
            $user->verifyPassword(new Password($password));
        } catch (InvalidPasswordException $e) {
            throw new InvalidArgumentException('Mot de passe actuel incorrect.', previous: $e);
        }
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(Connection $db, string $userBytes, string $now): array
    {
        $db->executeStatement(
            'DELETE FROM user_totp_recovery_code WHERE user_id = ?',
            [$userBytes],
            [ParameterType::BINARY],
        );

        $codes = TotpCodec::generateRecoveryCodes(self::RECOVERY_CODE_COUNT);
        foreach ($codes as $code) {
            $db->executeStatement(
                'INSERT INTO user_totp_recovery_code (id, user_id, code_hash, used_at, created_at) VALUES (?, ?, ?, NULL, ?)',
                [Uuid::uuid4()->getBytes(), $userBytes, $this->hashRecoveryCode($userBytes, $code), $now],
                [ParameterType::BINARY, ParameterType::BINARY, ParameterType::STRING, ParameterType::STRING],
            );
        }

        return $codes;
    }

    private function consumeRecoveryCode(Connection $db, string $userBytes, string $input): bool
    {
        $normalized = TotpCodec::normalizeRecoveryCode($input);
        if (strlen($normalized) !== 8) {
            return false;
        }
        $candidateHash = $this->hashRecoveryCode($userBytes, $normalized);
        $rows = $db->fetchAllAssociative(
            'SELECT id, code_hash FROM user_totp_recovery_code WHERE user_id = ? AND used_at IS NULL FOR UPDATE',
            [$userBytes],
            [ParameterType::BINARY],
        );
        foreach ($rows as $row) {
            if (is_string($row['code_hash'] ?? null) && hash_equals($row['code_hash'], $candidateHash)) {
                $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
                $db->executeStatement(
                    'UPDATE user_totp_recovery_code SET used_at = ? WHERE id = ?',
                    [$now, $row['id']],
                    [ParameterType::STRING, ParameterType::BINARY],
                );

                return true;
            }
        }

        return false;
    }

    private function hashRecoveryCode(string $userBytes, string $code): string
    {
        $normalized = TotpCodec::normalizeRecoveryCode($code);

        return hash_hmac('sha256', 'demobox/totp-recovery/v1|' . bin2hex($userBytes) . '|' . $normalized, $this->jwtKey());
    }

    private function aad(UserEntity $user): string
    {
        return 'user_totp:' . (string) $user->getId()->getValue();
    }

    private function userBytes(UserEntity $user): string
    {
        return $user->getId()->getValue()->getBytes();
    }

    private function db(): Connection
    {
        return $this->em->getConnection();
    }

    private function jwtKey(): string
    {
        $key = (string) env('JWT_TOKEN');
        if ($key === '') {
            throw new RuntimeException('JWT_TOKEN manquant.');
        }

        return $key;
    }

    /** @param array<string,mixed> $metadata */
    private function audit(UserEntity $user, string $action, string $outcome, array $metadata = []): void
    {
        $this->audit?->recordBestEffort(
            $action,
            $outcome,
            'user',
            (string) $user->getId()->getValue(),
            'account',
            (string) $user->getId()->getValue(),
            (string) $user->getCurrentWorkspace()?->getId()->getValue(),
            $metadata,
        );
    }
}
