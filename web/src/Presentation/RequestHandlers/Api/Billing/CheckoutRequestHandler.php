<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Commands\CreateOrderCommand;
use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Exceptions\CouponNotFoundException;
use Billing\Domain\Exceptions\InvalidCouponException;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\PurchaseToken;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use DomainException;
use InvalidArgumentException;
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
        $cmd->creatorSeats = isset($payload->creator_seats) ? (int) $payload->creator_seats : null;
        $cmd->learnerSeats = isset($payload->learner_seats) ? (int) $payload->learner_seats : null;

        try {
            /** @var OrderEntity */
            $order = $this->dispatcher->dispatch($cmd);
        } catch (InvalidArgumentException $th) {
            throw new HttpException(
                message: $th->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'seats_invalid',
            );
        } catch (InvalidCouponException | CouponNotFoundException $th) {
            throw $this->couponRefused($th);
        } catch (DomainException $th) {
            // The rule of the free plan, the only one left once the seats are validated.
            throw new HttpException(
                message: $th->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'free_plan_used',
            );
        }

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

        try {
            $order = $this->payments->completePaidCheckout($order);
        } catch (InvalidCouponException $th) {
            // Its last use taken meanwhile, or used already by this company: nothing was charged.
            throw $this->couponRefused($th);
        }

        return new JsonResponse(new OrderResource($order), StatusCode::CREATED);
    }

    private function couponRefused(\Throwable $th): HttpException
    {
        return new HttpException(
            message: 'Ce code promo n’est pas valable pour cette commande.',
            statusCode: StatusCode::UNPROCESSABLE_ENTITY,
            param: 'coupon',
            previous: $th,
            errorCode: 'invalid_coupon',
        );
    }

    private function validateRequest(ServerRequestInterface $req): void
    {
        $this->validator->validateRequest($req, [
            'id' => 'required|uuid',
            'gateway' => 'string',
            'coupon' => 'string|nullable',
            'creator_seats' => 'integer|min:1|max:1000',
            'learner_seats' => 'integer|min:0|max:100000',
        ]);

        /** @var UserEntity */
        $user = $req->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $workspace = $req->getAttribute(WorkspaceEntity::class);

        $this->ac->denyUnlessGranted(
            Permission::WORKSPACE_OWNER,
            $user,
            $workspace
        );
    }
}
