<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Commands\ReadOrderCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\OrderResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/** One order, for its receipt. An order of another company does not exist here. */
#[Route(path: '/orders/[uuid:id]', method: RequestMethod::GET)]
class ReadOrderRequestHandler extends BillingApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private WorkspaceAccessControl $ac,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $this->ac->getGrantedWorkspace(
            Permission::WORKSPACE_OWNER,
            $user,
            $request->getAttribute(WorkspaceEntity::class)
        );

        try {
            /** @var OrderEntity */
            $order = $this->dispatcher->dispatch(new ReadOrderCommand($request->getAttribute('id')));
        } catch (OrderNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        if (!$order->getWorkspace()->getId()->equals($ws->getId())) {
            throw new NotFoundException(param: 'id');
        }

        return new JsonResponse(new OrderResource($order));
    }
}
