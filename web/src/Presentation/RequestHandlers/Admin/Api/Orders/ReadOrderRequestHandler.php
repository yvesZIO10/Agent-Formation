<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Orders;

use Billing\Application\Commands\ReadOrderCommand;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\OrderResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/** One order for the screen of the administration, with its subscription and company. */
#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadOrderRequestHandler extends OrdersApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $order = $this->dispatcher->dispatch(new ReadOrderCommand($request->getAttribute('id')));
        } catch (OrderNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        return new JsonResponse(new OrderResource($order, ['subscription', 'workspace', 'workspace.user']));
    }
}
