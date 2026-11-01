<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Orders;

use Billing\Application\Commands\CancelOrderCommand;
use Billing\Application\Services\OrderPaymentService;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Billing\Application\Commands\ReadOrderCommand;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\OrderResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/[reject|approve:action]', method: RequestMethod::DELETE)]
class OrderStatusApi extends OrdersApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private OrderPaymentService $payments,
        private LoggerInterface $logger,
        private ?SecurityAuditTrail $audit = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $id = $request->getAttribute('id');
        $action = $request->getAttribute('action');
        /** @var UserEntity|null $actor */
        $actor = $request->getAttribute(UserEntity::class);
        $actorId = $actor
            ? (string) $actor->getId()->getValue()
            : null;

        try {
            if ($action === 'approve') {
                $body = $request->getParsedBody();
                $body = is_object($body) ? get_object_vars($body) : $body;
                $reference = is_array($body)
                    ? (string) ($body['payment_reference'] ?? '')
                    : '';

                $order = $this->payments->approveOfflinePayment(
                    $id,
                    $reference,
                    $actorId,
                );

                $this->logger->info('Offline order approved', [
                    'gateway' => $order->getPaymentGateway()->value,
                ]);
            } else {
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
            }
        } catch (OrderNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        } catch (
            InvalidOrderStateException
            | GatewayNotFoundException
            | PaymentException $th
        ) {
            throw new HttpException(
                message: 'Invalid order state',
                statusCode: StatusCode::BAD_REQUEST,
                previous: $th
            );
        }

        return new JsonResponse(new OrderResource($order, ['subscription', 'workspace', 'workspace.user']));
    }
}
