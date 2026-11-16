<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/** Every signed-in screen: React draws them from the path, the API guards them. */
#[Route(path: '/', method: RequestMethod::GET)]
#[Route(path: '/[**:path]', method: RequestMethod::GET)]
class ProductView extends AppView implements
    RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // A buyer of the market place has no company: their space is in the shop window (lot 6, palier 6, PR 3).
        $user = $request->getAttribute(UserEntity::class);
        if ($user instanceof UserEntity && $user->getCurrentWorkspace() === null) {
            return new RedirectResponse('/formations/mes-achats');
        }

        return new ViewResponse('/templates/product.twig');
    }
}
