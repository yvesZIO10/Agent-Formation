<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Commands\CreateOrderCommand;
use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\PurchaseToken;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\OrderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/checkout', method: RequestMethod::POST)]
class CheckoutRequestHandler extends BillingApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Validator $validator,
        private WorkspaceAccessControl $ac,
        private Dispatcher $dispatcher,
        private OrderPaymentService $payments,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validateRequest($request);
        $payload = (object) $request->getParsedBody();

        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        // Create an order...
        $cmd = new CreateOrderCommand($ws, $payload->id);

        if (property_exists($payload, 'coupon') && $payload->coupon) {
            $cmd->setCoupon($payload->coupon);
        }

        /** @var OrderEntity */
        $order = $this->dispatcher->dispatch($cmd);

        if ($order->getTotalPrice()->value > 0 && !$order->isPaid()) {
            // Pay for order...
            $requestedGateway = $payload->gateway ?? null;
            if (!is_string($requestedGateway) || $requestedGateway === '') {
                throw new UnprocessableEntityException('Payment gateway is required');
            }

            try {
                $resp = $this->payments->startCheckoutPayment(
                    $order,
                    $requestedGateway,
                );

                if ($resp instanceof UriInterface) {
                    return new JsonResponse(
                        [
                            'redirect' => (string) $resp
                        ]
                    );
                }

                if ($resp instanceof PurchaseToken) {
                    return new JsonResponse([
                        'id' => $order->getId()->getValue()->toString(),
                        'purchase_token' => $resp->value
                    ]);
                }

                $order = $this->payments->completeStartedPayment(
                    (string) $order->getId()->getValue(),
                    $resp,
                );

                return new JsonResponse(
                    new OrderResource($order),
                    StatusCode::CREATED
                );
            } catch (GatewayNotFoundException | PaymentException $th) {
                throw new HttpException(
                    message: 'Payment could not be started.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    previous: $th,
                    errorCode: 'payment_gateway_error',
                );
            }
        }

        $order = $this->payments->completePaidCheckout($order);

        return new JsonResponse(new OrderResource($order), StatusCode::CREATED);
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'id' => 'required|uuid',
            'gateway' => 'string',
            'coupon' => 'string|nullable'
        ]);

        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $workspace = $req->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::WORKSPACE_MANAGE,
            $user,
            $workspace
        );
    }
}
