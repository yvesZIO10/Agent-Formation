<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Account;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Application\Services\AuthenticationRateLimiter;
use User\Application\Services\TwoFactorService;
use User\Domain\Entities\UserEntity;

/**
 * Authenticated user's TOTP two-factor authentication management (`/api/account/two-factor*`).
 */
#[Route(path: '/two-factor', method: RequestMethod::GET)]
#[Route(path: '/two-factor/setup', method: RequestMethod::POST)]
#[Route(path: '/two-factor/confirm', method: RequestMethod::POST)]
#[Route(path: '/two-factor/recovery-codes', method: RequestMethod::POST)]
#[Route(path: '/two-factor', method: RequestMethod::DELETE)]
class TwoFactorRequestHandler extends AccountApi implements RequestHandlerInterface
{
    private const ATTEMPTS_PER_5MIN = 10;

    public function __construct(
        private TwoFactorService $twoFactor,
        private AuthenticationRateLimiter $rateLimiter,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();
        $body = self::body($request);
        $password = is_string($body['password'] ?? null) ? $body['password'] : null;
        $code = is_string($body['code'] ?? null) ? $body['code'] : '';
        $regenerates = $method === RequestMethod::POST->value && str_ends_with($path, '/recovery-codes');

        // Both checks of the current password are counted per person.
        if (
            ($regenerates || $method === RequestMethod::DELETE->value)
            && $this->rateLimiter->consumeReauthentication((string) $user->getId()->getValue()) > 0
        ) {
            throw new HttpException('Too many requests. Please try again later.', StatusCode::TOO_MANY_REQUESTS);
        }

        if ($method !== RequestMethod::GET->value && !str_ends_with($path, '/setup')) {
            $decision = $this->limiter->consume('account-2fa-user', (string) $user->getId()->getValue(), self::ATTEMPTS_PER_5MIN, 300);
            if (!$decision->allowed) {
                return new JsonResponse(
                    ['code' => 'too_many_requests', 'message' => 'Trop de tentatives. Réessayez dans quelques minutes.'],
                    StatusCode::TOO_MANY_REQUESTS,
                    ['Retry-After' => (string) max(1, $decision->retryAfter)],
                );
            }
        }

        try {
            if ($method === RequestMethod::GET->value) {
                return new JsonResponse(
                    ['data' => $this->twoFactor->status($user)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/setup')) {
                return new JsonResponse(
                    ['data' => $this->twoFactor->beginSetup($user)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            if ($method === RequestMethod::POST->value && str_ends_with($path, '/confirm')) {
                return new JsonResponse(
                    ['data' => $this->twoFactor->confirmSetup($user, $code)],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            if ($regenerates) {
                $codes = $this->twoFactor->regenerateRecoveryCodes($user, $password, $code);

                return new JsonResponse(
                    ['data' => ['recovery_codes' => $codes]],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }

            if ($method === RequestMethod::DELETE->value) {
                $this->twoFactor->disable($user, $password, $code);

                return new JsonResponse(
                    ['data' => ['enabled' => false]],
                    headers: ['Cache-Control' => 'no-store'],
                );
            }
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'two_factor_invalid',
                previous: $e,
            );
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'two_factor_unavailable',
                previous: $e,
            );
        }

        throw new HttpException(message: 'Action non prise en charge.', statusCode: StatusCode::BAD_REQUEST);
    }

    /** @return array<string,mixed> */
    private static function body(ServerRequestInterface $request): array
    {
        $parsed = $request->getParsedBody();
        if (is_array($parsed)) {
            return $parsed;
        }
        if (is_object($parsed)) {
            $decoded = json_decode((string) json_encode($parsed), true);

            return is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}
