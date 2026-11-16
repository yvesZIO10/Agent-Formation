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
class PurchasesRequestHandler extends Api implements RequestHandlerInterface
{
    public function __construct(private Purchases $purchases)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        if ($request->getMethod() === RequestMethod::POST->value) {
            try {
                return new JsonResponse(['data' => $this->purchases->start($user, $this->payload($request)['listings'] ?? null, $this->payload($request)['coupon'] ?? null)], StatusCode::CREATED);
            } catch (InvalidArgumentException $refused) {
                throw new HttpException(message: $refused->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_purchase');
            } catch (PaymentException) {
                throw new HttpException(message: 'The payment could not start. Try again in a moment.', statusCode: StatusCode::BAD_GATEWAY, errorCode: 'payment_gateway_error');
            }
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->purchases->mine($user)], headers: ['Cache-Control' => 'no-store']);
    }
}
