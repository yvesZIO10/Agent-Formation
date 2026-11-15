<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Market;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Listings;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The market place, for the super-admin (lot 6, palier 6, PR 1): the courses to check, put online, refused or
 * withdrawn with a reason; the categories of the market place, common to all the companies.
 */
#[Path('/market')]
#[Route(path: '/listings', method: RequestMethod::GET)]
#[Route(path: '/listings/[uuid:lid]/[approve|reject|withdraw:decision]', method: RequestMethod::POST)]
#[Route(path: '/categories', method: RequestMethod::GET)]
#[Route(path: '/categories', method: RequestMethod::POST)]
#[Route(path: '/categories/[uuid:cid]', method: RequestMethod::PATCH)]
#[Route(path: '/categories/[uuid:cid]', method: RequestMethod::DELETE)]
class MarketRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private Listings $listings,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];
        $method = $request->getMethod();

        try {
            if (str_contains($request->getUri()->getPath(), '/market/listings')) {
                if ($request->getAttribute('decision') !== null) {
                    $this->listings->decide((string) $request->getAttribute('lid'), (string) $request->getAttribute('decision'), $body['reason'] ?? null, $user);
                }

                return new JsonResponse(['data' => $this->listings->queue()], headers: ['Cache-Control' => 'no-store']);
            }
            $cid = $request->getAttribute('cid');
            if ($method === RequestMethod::POST->value) {
                $this->listings->addCategory($body['name'] ?? null, $body['parent_id'] ?? null);
            } elseif ($method === RequestMethod::PATCH->value) {
                $this->listings->renameCategory((string) $cid, $body['name'] ?? null);
            } elseif ($method === RequestMethod::DELETE->value) {
                $this->listings->removeCategory((string) $cid);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_listing');
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->listings->categories()], headers: ['Cache-Control' => 'no-store']);
    }
}
