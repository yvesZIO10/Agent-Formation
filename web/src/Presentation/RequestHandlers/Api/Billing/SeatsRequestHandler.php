<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\OrderResource;
use Presentation\Resources\Api\SubscriptionResource;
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
 * The seats of the subscription, as Claude Team: the owner gives the totals
 * wanted. More seats are paid at once at the prorata, on the card kept for the
 * renewals or on the payment page, and count once paid. Fewer seats wait for
 * the renewal, never below the seats taken, and nothing is refunded.
 */
#[Route(path: '/seats', method: RequestMethod::POST)]
class SeatsRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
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

        $this->validator->validateRequest($request, [
            'creator_seats' => 'required|integer|min:1|max:1000',
            'learner_seats' => 'required|integer|min:0|max:100000',
        ]);
        $payload = (object) $request->getParsedBody();
        $creators = (int) $payload->creator_seats;
        $learners = (int) $payload->learner_seats;

        $subscription = $ws->getEntitledSubscription();
        if ($subscription === null || !$subscription->isBoughtBySeat()) {
            throw new HttpException(
                message: 'This subscription is not bought by the seat: choose a plan first.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'seats_not_bought',
            );
        }
        if ($creators < $ws->seatsTaken(true) || $learners < $ws->seatsTaken(false)) {
            throw $this->invalid('Fewer seats than the people of the company and the invitations pending.');
        }
        $cap = $subscription->getPlan()->getMemberCap()->value;
        if ($cap !== null && $creators + $learners - 1 > $cap) {
            throw $this->invalid('More seats than the plan allows.');
        }

        $currentCreators = (int) $subscription->seatsOf(true);
        $currentLearners = (int) $subscription->seatsOf(false);
        $subscription->scheduleSeats(
            $creators < $currentCreators ? $creators : null,
            $learners < $currentLearners ? $learners : null,
        );
        $this->em->flush();

        $more = [max(0, $creators - $currentCreators), max(0, $learners - $currentLearners)];
        if ($more === [0, 0]) {
            return new JsonResponse(['subscription' => new SubscriptionResource($subscription)]);
        }

        $order = OrderEntity::forSeats($subscription, $subscription->getOrder()?->getCurrencyCode() ?? CurrencyCode::XOF, ...$more);
        $this->orders->add($order);

        try {
            if ($order->getTotalPrice()->value === 0) {
                $order->pay();

                return new JsonResponse(new OrderResource($this->payments->completePaidCheckout($order)), StatusCode::CREATED);
            }
            if ($subscription->getPaymentAuthorization() !== null) {
                return new JsonResponse(new OrderResource($this->payments->chargeKeptCard($order, $this->paystack)), StatusCode::CREATED);
            }

            $answer = $this->payments->startCheckoutPayment($order, Paystack::LOOKUP_KEY);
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
            : new JsonResponse(new OrderResource($order), StatusCode::CREATED);
    }

    private function invalid(string $message): HttpException
    {
        return new HttpException(message: $message, statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'seats_invalid');
    }
}
