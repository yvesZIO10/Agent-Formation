<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use DomainException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\OrderResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\CurrencyCode;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Minutes of video bought in advance, as the usage credits of Claude Team:
 * only the owner buys them, paid at once, valid 12 months, never refunded.
 */
#[Route(path: '/credits', method: RequestMethod::POST)]
class BuyCreditsRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private OrderRepositoryInterface $orders,
        private OrderPaymentService $payments,
        private Paystack $paystack,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, $request->getAttribute(WorkspaceEntity::class));
        $this->validator->validateRequest($request, ['minutes' => 'required|integer|min:1|max:100000']);
        $minutes = (int) ((object) $request->getParsedBody())->minutes;

        $subscription = $ws->getEntitledSubscription() ?? throw new HttpException(
            message: 'Minutes in advance come with a subscription.',
            statusCode: StatusCode::CONFLICT,
            errorCode: 'seats_not_bought',
        );

        try {
            $order = OrderEntity::forCredits($subscription, $subscription->getOrder()?->getCurrencyCode() ?? CurrencyCode::XOF, $minutes);
        } catch (DomainException $th) {
            throw new HttpException(message: $th->getMessage(), statusCode: StatusCode::CONFLICT, previous: $th, errorCode: 'credits_not_sold');
        }
        $this->orders->add($order);

        try {
            $answer = $this->payments->payDuringPeriod($order, $this->paystack);
        } catch (GatewayNotFoundException | PaymentException $th) {
            throw new HttpException(
                message: 'Payment could not be started.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                previous: $th,
                errorCode: 'payment_gateway_error',
            );
        }

        return $answer instanceof UriInterface
            ? new JsonResponse(['redirect' => (string) $answer])
            : new JsonResponse(new OrderResource($answer), StatusCode::CREATED);
    }
}
