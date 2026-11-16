<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Market;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use Learning\Application\Basket;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The basket of the market place (lot 6, palier 6, PR 4), one's own, signed in: what it holds, courses added
 * (those a visitor kept in their browser too), one removed. It is paid by « Buy » (PurchasesRequestHandler).
 */
#[Path('/market/basket')]
#[Route(path: '', method: RequestMethod::GET)]
#[Route(path: '', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:lid]', method: RequestMethod::DELETE)]
class BasketRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private Basket $basket)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $data = match ($request->getMethod()) {
            RequestMethod::PUT->value => $this->basket->add($user, $this->payload($request)['listings'] ?? null),
            RequestMethod::DELETE->value => $this->basket->remove($user, (string) $request->getAttribute('lid')),
            default => $this->basket->of($user),
        };

        return new JsonResponse(['data' => $data], headers: ['Cache-Control' => 'no-store']);
    }
}
