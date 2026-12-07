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

class UserJwt
{
    public const AUTHN_LOCAL = 'local';
    public const TTL_SHORT = 7200; // 2 hours
    public const TTL_LONG = 604800; // 7 days
    /** A short session lasts 2 h after the last activity, never more than this after logging in (t28). */
    public const SHORT_SESSION_MAX = 43200; // 12 hours
    /** Seconds a clock may lag behind the one that signed the token. */
    private const CLOCK_SKEW = 60;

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
        // A clock stepped back a second (a VM resyncing) made the library refuse a token
        // just signed: « iat » after now, 401 at random in the suite. The 60 s accepted
        // below apply to the library too; the leeway is static, so it is put back.
        $leeway = JWT::$leeway;
        JWT::$leeway = max($leeway, self::CLOCK_SKEW);
        try {
            $payload = JWT::decode($jwt, $key);
        } finally {
            JWT::$leeway = $leeway;
        }

        if (isset($payload->purpose)) {
            throw new UnexpectedValueException('Non-session JWT purpose rejected.');
        }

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

        if ((int) $payload->iat > time() + self::CLOCK_SKEW) {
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
        if ($authnSource !== self::AUTHN_LOCAL) {
            throw new UnexpectedValueException('Unknown JWT authentication source.');
        }

        return new UserJwt(
            $user,
            $exp,
            csrfHash: isset($payload->csrf_hash) && is_string($payload->csrf_hash)
                ? $payload->csrf_hash
                : null,
            authnSource: $authnSource,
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
        ?int $issuedAt = null,
    ) {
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

        return new self(
            $this->user,
            new DateTimeImmutable('@' . $later),
            csrfHash: $this->csrfHash,
            authnSource: $this->authnSource,
            issuedAt: $this->issuedAt
        );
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

        if ($this->csrfHash !== null) {
            $payload['csrf_hash'] = $this->csrfHash;
        }

        return JWT::encode($payload, env('JWT_TOKEN'), 'HS256');
    }
}
