<?php

declare(strict_types=1);

namespace Presentation\Response\Api\Auth;

use Easy\Http\Message\StatusCode;
use LogicException;
use Presentation\Cookies\PasswordRecoveryCookieManager;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use User\Application\Services\PasswordResetResult;

final class PasswordResetResponseFactory
{
    public function __construct(
        private PasswordRecoveryCookieManager $cookies,
    ) {
    }

    public function crossOrigin(): JsonResponse
    {
        return new JsonResponse(
            ['message' => function_exists('__') ? __('The request could not be verified.') : 'La requête n’a pas pu être vérifiée.'],
            StatusCode::FORBIDDEN,
            self::sensitiveHeaders(),
        );
    }

    public function invalid(string $userId): JsonResponse
    {
        return new JsonResponse(
            ['message' => function_exists('__') ? __('The recovery request is invalid or expired.') : 'La demande de réinitialisation est invalide ou expirée.'],
            StatusCode::NOT_FOUND,
            [
                ...self::sensitiveHeaders(),
                'Set-Cookie' => $this->cookies->expiredHeader($userId),
            ],
        );
    }

    public function fromResult(
        string $userId,
        PasswordResetResult $result,
    ): ResponseInterface {
        return match ($result->outcome) {
            PasswordResetResult::SUCCESS => $this->success($userId),
            PasswordResetResult::INVALID => $this->invalid($userId),
            PasswordResetResult::THROTTLED => $this->throttled(
                $result->retryAfter,
            ),
            default => throw new LogicException('Unknown password-reset result.'),
        };
    }

    private function success(string $userId): EmptyResponse
    {
        return new EmptyResponse(headers: [
            ...self::sensitiveHeaders(),
            'Set-Cookie' => $this->cookies->expiredHeader($userId),
        ]);
    }

    private function throttled(int $retryAfter): JsonResponse
    {
        return new JsonResponse(
            ['message' => function_exists('__') ? __('Too many requests. Please try again later.') : 'Trop de tentatives. Veuillez réessayer plus tard.'],
            StatusCode::TOO_MANY_REQUESTS,
            [
                ...self::sensitiveHeaders(),
                'Retry-After' => (string) $retryAfter,
            ],
        );
    }

    /** @return array<string,string> */
    private static function sensitiveHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, private',
            'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ];
    }
}
