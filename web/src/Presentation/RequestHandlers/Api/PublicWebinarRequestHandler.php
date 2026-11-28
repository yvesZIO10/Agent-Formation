<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Learning\Application\WebinarFunnel;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ClientIpMiddleware;
use Presentation\RequestHandlers\AbstractRequestHandler;
use Presentation\Response\JsonResponse;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Security\PersistentRateLimiter;
use User\Domain\Entities\UserEntity;

/**
 * Public unauthenticated Webinar Funnel API (`/api/public/webinars/{slug}`) (Lot 10, PR 2).
 * Only serves scheduled, live or ended webinars; drafts and archived webinars return 404.
 */
#[Path('/api/public/webinars')]
#[Middleware(ClientIpMiddleware::class)]
#[Route(path: '/[:slug]', method: RequestMethod::GET)]
#[Route(path: '/[:slug]/register', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/ics', method: RequestMethod::GET)]
#[Route(path: '/[:slug]/cta-click', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/event', method: RequestMethod::POST)]
#[Route(path: '/[:slug]/logo', method: RequestMethod::GET)]
class PublicWebinarRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public const REGISTRATIONS_PER_HOUR_IP = 20;
    public const CTA_CLICKS_PER_HOUR_IP = 60;
    public const EVENTS_PER_HOUR_IP = 180;

    public function __construct(
        private WebinarFunnel $funnel,
        private PersistentRateLimiter $limiter,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $slug = (string) $request->getAttribute('slug');
        $path = $request->getUri()->getPath();
        $method = $request->getMethod();
        $ip = $request->getAttribute(ClientIpMiddleware::class);
        $clientIp = is_string($ip) && $ip !== '' ? $ip : 'unknown';

        if ($method === RequestMethod::GET->value && str_ends_with($path, '/logo')) {
            $png = $this->funnel->publicLogo($slug);
            if ($png === null) {
                throw new NotFoundException(param: 'slug');
            }
            $stream = new Stream('php://temp', 'wb+');
            $stream->write($png);
            $stream->rewind();

            return new Response($stream, StatusCode::OK, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'public, max-age=300',
            ]);
        }

        if ($method === RequestMethod::GET->value && str_ends_with($path, '/ics')) {
            $ics = $this->funnel->ics($slug);
            if ($ics === null) {
                throw new NotFoundException(param: 'slug');
            }
            $stream = new Stream('php://temp', 'wb+');
            $stream->write($ics['content']);
            $stream->rewind();

            return new Response($stream, StatusCode::OK, [
                'Content-Type' => 'text/calendar; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="' . $ics['filename'] . '"',
                'Cache-Control' => 'no-store',
            ]);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/register')) {
            if (!$this->limiter->consume('webinar-register', $clientIp, self::REGISTRATIONS_PER_HOUR_IP, 3600)->allowed) {
                throw new HttpException(
                    message: 'Trop de demandes d’inscription depuis cette connexion. Réessayez plus tard.',
                    statusCode: StatusCode::TOO_MANY_REQUESTS,
                    errorCode: 'too_many_registrations',
                );
            }
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $user = $request->getAttribute(UserEntity::class);
            try {
                $res = $this->funnel->register(
                    $slug,
                    is_array($body) ? $body : [],
                    $user instanceof UserEntity ? $user : null,
                );
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_registration');
            }

            return new JsonResponse(['data' => $res], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/cta-click')) {
            if (!$this->limiter->consume('webinar-cta', $clientIp, self::CTA_CLICKS_PER_HOUR_IP, 3600)->allowed) {
                throw new HttpException(
                    message: 'Trop de requêtes.',
                    statusCode: StatusCode::TOO_MANY_REQUESTS,
                    errorCode: 'too_many_requests',
                );
            }
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $token = is_array($body) && is_string($body['token'] ?? null) ? $body['token'] : '';
            $recorded = $this->funnel->recordCtaClick($slug, $token);

            return new JsonResponse(['data' => ['recorded' => $recorded]], headers: ['Cache-Control' => 'no-store']);
        }

        if ($method === RequestMethod::POST->value && str_ends_with($path, '/event')) {
            if (!$this->limiter->consume('webinar-event', $clientIp, self::EVENTS_PER_HOUR_IP, 3600)->allowed) {
                throw new HttpException(
                    message: 'Trop de requêtes.',
                    statusCode: StatusCode::TOO_MANY_REQUESTS,
                    errorCode: 'too_many_requests',
                );
            }
            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $eventType = is_array($body) && is_string($body['event'] ?? null) ? $body['event'] : '';
            $token = is_array($body) && is_string($body['token'] ?? null) ? $body['token'] : null;
            $meta = is_array($body) && is_array($body['meta'] ?? null) ? $body['meta'] : [];
            $recorded = $this->funnel->trackEvent($slug, $eventType, $clientIp, $token, $meta);

            return new JsonResponse(['data' => ['recorded' => $recorded]], headers: ['Cache-Control' => 'no-store']);
        }

        $page = $this->funnel->publicPage($slug);
        if ($page === null) {
            throw new NotFoundException(param: 'slug');
        }

        return new JsonResponse(['data' => $page], headers: ['Cache-Control' => 'no-store']);
    }
}
