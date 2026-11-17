<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Market;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Moderation;
use Presentation\Exceptions\HttpException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;

/**
 * « Signaler cette formation » on the shop window (lot 6, palier 7, PR 2), open to every visitor, signed in or not
 * (decided on 17/11): 5 reports an hour at most from one connection; once a signed-in person for a course.
 */
#[Path('/api/market')]
#[Route(path: '/courses/[uuid:lid]/report', method: RequestMethod::POST)]
#[Middleware(ClientIpMiddleware::class)]
class ListingReportRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public const PER_HOUR = 5;

    public function __construct(
        private Moderation $moderation,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        if (!$this->limiter->consume('listing-report', is_string($ip) && $ip !== '' ? $ip : 'unknown', self::PER_HOUR, 3600)->allowed) {
            throw new HttpException(message: 'Too many reports from this connection: try again in an hour.', statusCode: StatusCode::TOO_MANY_REQUESTS, errorCode: 'too_many_reports');
        }
        $user = $request->getAttribute(UserEntity::class);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);

        try {
            $this->moderation->reportListing((string) $request->getAttribute('lid'), $user instanceof UserEntity ? $user : null, is_array($body) ? $body : []);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_report');
        }

        return new EmptyResponse();
    }
}
