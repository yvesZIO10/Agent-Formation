<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Orders;

use Billing\Application\Commands\CancelOrderCommand;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Billing\Application\Commands\ReadOrderCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\OrderResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/[reject:action]', method: RequestMethod::DELETE)]
class OrderStatusApi extends OrdersApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        /** @var UserEntity|null $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $actorId = $actor
            ? (string) $actor->getId()->getValue()
            : null;

        try {
            $this->dispatcher->dispatch(new CancelOrderCommand($id));

            /** @var OrderEntity $order */
            $order = $this->dispatcher->dispatch(
                new ReadOrderCommand($id)
            );
            $this->audit?->recordBestEffort(
                'billing.order_decision',
                'rejected',
                'admin',
                $actorId,
                'order',
                (string) $order->getId()->getValue(),
                (string) $order->getWorkspace()->getId()->getValue(),
            );
        } catch (OrderNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (InvalidOrderStateException $th) {
            throw new HttpException(
                message: 'Invalid order state',
                statusCode: StatusCode::BAD_REQUEST,
                previous: $th
            );
        }

        return new JsonResponse(new OrderResource($order, ['subscription', 'workspace', 'workspace.user']));
    }
}
