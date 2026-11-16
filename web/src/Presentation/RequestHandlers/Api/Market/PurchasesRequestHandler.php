<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Market;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Purchases;
use Learning\Application\Refunds;
use Ramsey\Uuid\Uuid;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Api\Api;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The purchases of the market place (lot 6, palier 6, PR 3), signed in, a company or not: what this person bought,
 * and « Buy now », which hands the page of Paystack where it is paid.
 */
#[Path('/market/purchases')]
#[Route(path: '', method: RequestMethod::GET)]
#[Route(path: '', method: RequestMethod::POST)]
#[Route(path: '/refunds', method: RequestMethod::POST)]
class PurchasesRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(
        private Purchases $purchases,
        private Refunds $refunds,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        // A refund asked, with a reason (decided on 16/11).
        if (str_ends_with($request->getUri()->getPath(), '/refunds')) {
            try {
                $this->refunds->request($user, $this->payload($request)['course_id'] ?? null, $this->payload($request)['reason'] ?? null);
            } catch (InvalidArgumentException $refused) {
                throw new HttpException(message: $refused->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_refund');
            }

            return new JsonResponse(['object' => 'list', 'data' => $this->mine($user)], headers: ['Cache-Control' => 'no-store']);
        }
        if ($request->getMethod() === RequestMethod::POST->value) {
            try {
                return new JsonResponse(['data' => $this->purchases->start($user, $this->payload($request)['listings'] ?? null, $this->payload($request)['coupon'] ?? null)], StatusCode::CREATED);
            } catch (InvalidArgumentException $refused) {
                throw new HttpException(message: $refused->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_purchase');
            } catch (PaymentException) {
                throw new HttpException(message: 'The payment could not start. Try again in a moment.', statusCode: StatusCode::BAD_GATEWAY, errorCode: 'payment_gateway_error');
            }
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->mine($user)], headers: ['Cache-Control' => 'no-store']);
    }

    /**
     * What this person bought, each course saying whether a refund may still be asked, and by when.
     *
     * @return list<array<string,mixed>>
     */
    private function mine(UserEntity $user): array
    {
        return array_map(fn(array $item): array => $item + [
            'refundable' => $this->refunds->refundable([
                'refund_status' => $item['refund']['status'] ?? null,
                'paid_at' => $item['paid_at'],
                'course_id' => Uuid::fromString($item['course_id'])->getBytes(),
                'user_id' => $user->getId()->getValue()->getBytes(),
            ]),
            'refund_until' => $this->refunds->days() === 0 ? null : $item['paid_at'] + $this->refunds->days() * 86400,
        ], $this->purchases->mine($user));
    }
}
