<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Billing;

use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Entities\OrderEntity;
use Billing\Domain\Entities\PlanEntity;
use Billing\Domain\Exceptions\PlanNotFoundException;
use Billing\Domain\Repositories\OrderRepositoryInterface;
use Billing\Domain\Repositories\PlanRepositoryInterface;
use Billing\Domain\ValueObjects\BillingCycle;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Paystack\Paystack;
use DomainException;
use Easy\Container\Attributes\Inject;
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
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Intl\Currencies;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Recharging the credit of the company, as in Avatawork (décision du 06/12): a pack (a one-time plan of the
 * administration) or any amount at the founder's rate (`billing.custom_credits`, `billing.credits_per_currency`).
 * Only the owner pays, with a subscription; Paystack confirms, then the credits are added.
 */
#[Route(path: '/topup', method: RequestMethod::POST)]
class TopUpRequestHandler extends BillingApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private PlanRepositoryInterface $plans,
        private OrderRepositoryInterface $orders,
        private OrderPaymentService $payments,
        private Paystack $paystack,
        #[Inject('option.billing.custom_credits.enabled')]
        private mixed $customEnabled = null,
        #[Inject('option.billing.credits_per_currency')]
        private mixed $creditsPerCurrency = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $ws = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, $request->getAttribute(WorkspaceEntity::class));
        $this->validator->validateRequest($request, ['pack' => 'uuid|nullable', 'amount' => 'integer|min:1|max:100000000']);
        $payload = (object) $request->getParsedBody();

        $subscription = $ws->getEntitledSubscription() ?? throw new HttpException(
            message: 'Credits are added to a subscription.',
            statusCode: StatusCode::CONFLICT,
            errorCode: 'seats_not_bought',
        );
        $currency = $subscription->getOrder()?->getCurrencyCode() ?? CurrencyCode::XOF;

        if (isset($payload->pack)) {
            try {
                $pack = $this->plans->ofId(new Id($payload->pack));
            } catch (PlanNotFoundException) {
                $pack = null;
            }
            if (!$pack instanceof PlanEntity || !$pack->isAvailable() || $pack->getBillingCycle() !== BillingCycle::ONE_TIME) {
                throw new HttpException(message: 'This pack is not sold.', statusCode: StatusCode::NOT_FOUND, errorCode: 'pack_not_found');
            }
            [$credits, $price] = [(float) $pack->getCreatorCredits(), $pack->getPrice()->value];
        } elseif (isset($payload->amount)) {
            $rate = (float) $this->creditsPerCurrency;
            if (!$this->customEnabled || $rate <= 0) {
                throw new HttpException(message: 'Credits are not sold at any amount.', statusCode: StatusCode::CONFLICT, errorCode: 'custom_credits_disabled');
            }
            $price = (int) $payload->amount;
            $credits = $price / 10 ** Currencies::getFractionDigits($currency->value) * $rate;
        } else {
            throw new HttpException(message: 'Choose a pack or an amount.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'topup_empty');
        }

        try {
            $order = OrderEntity::forTopUp($subscription, $currency, $credits, $price);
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
