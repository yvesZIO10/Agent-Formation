<?php

declare(strict_types=1);

namespace Presentation\Jwt;

use Application;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use Firebase\JWT\BeforeValidException;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use InvalidArgumentException;
use Firebase\JWT\SignatureInvalidException;
use Ramsey\Uuid\Uuid;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use UnexpectedValueException;
use User\Application\Commands\ReadUserCommand;
use User\Domain\Entities\UserEntity;
use User\Domain\Exceptions\UserNotFoundException;
use Microsoft\Application\Security\MicrosoftWorkspaceSessionContext;
use Microsoft\Application\Security\MicrosoftWorkspaceSessionGuard;
use Shared\Domain\ValueObjects\Id;

class UserJwt
{
    public const AUTHN_LOCAL = 'local';
    public const AUTHN_MICROSOFT = 'microsoft';
    public const TTL_SHORT = 7200; // 2 hours
    public const TTL_LONG = 604800; // 7 days
    /** A short session lasts 2 h after the last activity, never more than this after logging in (t28). */
    public const SHORT_SESSION_MAX = 43200; // 12 hours

    private DateTimeInterface $expiresAt;
    private ?string $csrfHash;
    private int $issuedAt;

    /**
     * @param string $jwt
     * @return UserJwt
     * @throws InvalidArgumentException
     * @throws DomainException
     * @throws UnexpectedValueException
     * @throws SignatureInvalidException
     * @throws BeforeValidException
     * @throws ExpiredException
     * @throws NoHandlerFoundException
     * @throws UserNotFoundException
     */
    public static function createFromJwtString(string $jwt): UserJwt
    {
        $key = new Key(env('JWT_TOKEN'), 'HS256');
        $payload = JWT::decode($jwt, $key);

        if (!isset($payload->exp) || !is_numeric($payload->exp)) {
            throw new UnexpectedValueException('JWT expiration claim is required.');
        }

        if (
            !isset($payload->sub, $payload->iat, $payload->jti, $payload->sv)
            || !is_string($payload->sub)
            || !is_numeric($payload->iat)
            || !is_string($payload->jti)
            || !is_numeric($payload->sv)
        ) {
            throw new UnexpectedValueException(
                'JWT session claims are incomplete.'
            );
        }

        if ((int) $payload->iat > time() + 60) {
            throw new UnexpectedValueException('JWT issued-at claim is invalid.');
        }

        $exp = new DateTime('@' . $payload->exp);

        $dispatcher = Application::make(Dispatcher::class);

        // uuid is for backwards compatibility
        $cmd = new ReadUserCommand($payload->sub ?? $payload->uuid);

        /** @var UserEntity $user */
        $user = $dispatcher->dispatch($cmd);

        if ((int) $payload->sv !== $user->getSessionVersion()) {
            throw new UnexpectedValueException('JWT session has been revoked.');
        }

        $authnSource = isset($payload->authn_source) && is_string($payload->authn_source)
            ? $payload->authn_source
            : self::AUTHN_LOCAL;
        $microsoftContext = null;
        if ($authnSource === self::AUTHN_MICROSOFT) {
            try {
                $legacyMicrosoftSessionEnabled = (bool) Application::make(
                    'option.microsoft.sso.workspace_session_legacy',
                );
            } catch (\Throwable) {
                $legacyMicrosoftSessionEnabled = true;
            }
            if (!$legacyMicrosoftSessionEnabled) {
                throw new UnexpectedValueException('Legacy Microsoft workspace sessions are disabled.');
            }
            foreach (['identity_ref', 'workspace_ref', 'connection_ref', 'iav', 'mav', 'cav', 'wav'] as $claim) {
                if (!isset($payload->{$claim})) {
                    throw new UnexpectedValueException('Microsoft JWT authorization claims are incomplete.');
                }
            }
            $microsoftContext = new MicrosoftWorkspaceSessionContext(
                new Id((string) $payload->identity_ref),
                new Id((string) $payload->workspace_ref),
                new Id((string) $payload->connection_ref),
                (int) $payload->iav,
                (int) $payload->mav,
                (int) $payload->cav,
                (int) $payload->wav,
            );
            Application::make(MicrosoftWorkspaceSessionGuard::class)->assertValid(
                $user,
                $microsoftContext,
            );
        } elseif ($authnSource !== self::AUTHN_LOCAL) {
            throw new UnexpectedValueException('Unknown JWT authentication source.');
        }

        return new UserJwt(
            $user,
            $exp,
            csrfHash: isset($payload->csrf_hash) && is_string($payload->csrf_hash)
                ? $payload->csrf_hash
                : null,
            authnSource: $authnSource,
            microsoftContext: $microsoftContext,
            issuedAt: (int) $payload->iat,
        );
    }

    /**
     * @param UserEntity $user
     * @param DateTimeInterface|int $expiresAt TTL in seconds when int
     * @return void
     */
    public function __construct(
        public readonly UserEntity $user,
        DateTimeInterface|int $expiresAt = self::TTL_SHORT,
        ?string $csrfToken = null,
        ?string $csrfHash = null,
        private string $authnSource = self::AUTHN_LOCAL,
        private ?MicrosoftWorkspaceSessionContext $microsoftContext = null,
        ?int $issuedAt = null,
    ) {
        if ($this->authnSource === self::AUTHN_MICROSOFT && $expiresAt === self::TTL_LONG) {
            throw new InvalidArgumentException('Microsoft sessions cannot use the long TTL.');
        }
        if (($this->authnSource === self::AUTHN_MICROSOFT) !== ($this->microsoftContext !== null)) {
            throw new InvalidArgumentException('Microsoft sessions require a complete authorization context.');
        }
        $this->expiresAt = $expiresAt instanceof DateTimeInterface
            ? $expiresAt
            : new DateTimeImmutable('+' . $expiresAt . ' seconds');
        $this->csrfHash = $csrfHash ?? (
            $csrfToken !== null ? hash('sha256', $csrfToken) : null
        );
        $this->issuedAt = $issuedAt ?? time();
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function validatesCsrfToken(string $token): bool
    {
        return $this->csrfHash !== null
            && $token !== ''
            && hash_equals($this->csrfHash, hash('sha256', $token));
    }

    /**
     * The same session with a later end, for someone still working (t28: Yves was sent back to
     * the login page every 2 h in the middle of the recette). Only a short session past half its
     * life is renewed, and never beyond 12 h after logging in: « iat » stays the login time, so the
     * recent-login checks keep their meaning. Null when there is nothing to renew.
     */
    public function renewed(?int $now = null): ?self
    {
        $now ??= time();
        $end = $this->expiresAt->getTimestamp();
        if ($end - $this->issuedAt > self::SHORT_SESSION_MAX || $end - $now > intdiv(self::TTL_SHORT, 2)) {
            return null;
        }
        $later = min($now + self::TTL_SHORT, $this->issuedAt + self::SHORT_SESSION_MAX);
        if ($later <= $end) {
            return null;
        }

        return new self($this->user, new DateTimeImmutable('@' . $later), csrfHash: $this->csrfHash,
            authnSource: $this->authnSource, microsoftContext: $this->microsoftContext, issuedAt: $this->issuedAt);
    }

    public function wasIssuedWithin(int $seconds): bool
    {
        return $seconds > 0 && $this->issuedAt >= time() - $seconds;
    }

    /**
     * @return string
     * @throws DomainException
     */
    public function getJwtString(): string
    {
        $u = $this->user;

        $payload = [
            'sub' => (string) $u->getId()->getValue(),
            'iat' => $this->issuedAt,
            'jti' => Uuid::uuid4()->toString(),
            'sv' => $u->getSessionVersion(),
            'authn_source' => $this->authnSource,
            'exp' => $this->expiresAt->getTimestamp(),
        ];

        if ($this->microsoftContext !== null) {
            $payload += [
                'identity_ref' => (string) $this->microsoftContext->identityId->getValue(),
                'workspace_ref' => (string) $this->microsoftContext->workspaceId->getValue(),
                'connection_ref' => (string) $this->microsoftContext->connectionId->getValue(),
                'iav' => $this->microsoftContext->identityAuthzVersion,
                'mav' => $this->microsoftContext->membershipAuthzVersion,
                'cav' => $this->microsoftContext->connectionAuthzVersion,
                'wav' => $this->microsoftContext->workspaceAuthzVersion,
            ];
        }

        if ($this->csrfHash !== null) {
            $payload['csrf_hash'] = $this->csrfHash;
        }

        return JWT::encode($payload, env('JWT_TOKEN'), 'HS256');
    }
}
