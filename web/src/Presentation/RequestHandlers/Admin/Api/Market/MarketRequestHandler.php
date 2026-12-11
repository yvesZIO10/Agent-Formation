<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Market;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Path;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Billing\Infrastructure\Payments\Exceptions\UnknownOutcomeException;
use Learning\Application\Listings;
use Learning\Application\Payouts;
use Learning\Application\Refunds;
use Presentation\Exceptions\HttpException;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The market place, for the super-admin (lot 6, palier 6, PR 1): the courses to check, put online, refused or
 * withdrawn with a reason; the categories of the market place, common to all the companies.
 */
#[Path('/market')]
#[Route(path: '/listings', method: RequestMethod::GET)]
#[Route(path: '/listings/[uuid:lid]/[approve|reject|withdraw:decision]', method: RequestMethod::POST)]
#[Route(path: '/payouts', method: RequestMethod::GET)]
#[Route(path: '/payouts/run', method: RequestMethod::POST)]
#[Route(path: '/payouts/[uuid:pid]/retry', method: RequestMethod::POST)]
#[Route(path: '/refunds', method: RequestMethod::GET)]
#[Route(path: '/refunds/[uuid:rid]/[grant|refuse:decision]', method: RequestMethod::POST)]
#[Route(path: '/categories', method: RequestMethod::GET)]
#[Route(path: '/categories', method: RequestMethod::POST)]
#[Route(path: '/categories/[uuid:cid]', method: RequestMethod::PATCH)]
#[Route(path: '/categories/[uuid:cid]', method: RequestMethod::DELETE)]
class MarketRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private Listings $listings,
        private Refunds $refunds,
        private Payouts $payouts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];
        $method = $request->getMethod();

        try {
            // The payouts to the companies (PR 5): sent at each payout date, or at once; a failed one sent again.
            if (str_contains($request->getUri()->getPath(), '/market/payouts')) {
                if (str_ends_with($request->getUri()->getPath(), '/run')) {
                    $this->payouts->run(true);
                } elseif ($request->getAttribute('pid') !== null) {
                    $this->payouts->retry((string) $request->getAttribute('pid'));
                }

                return new JsonResponse(['object' => 'list', 'data' => $this->payouts->all(), 'every' => $this->payouts->every()], headers: ['Cache-Control' => 'no-store']);
            }
            // The refunds asked by the buyers: granted, Paystack refunds; or refused with a reason.
            if (str_contains($request->getUri()->getPath(), '/market/refunds')) {
                if ($request->getAttribute('decision') !== null) {
                    try {
                        $this->refunds->decide((string) $request->getAttribute('rid'), (string) $request->getAttribute('decision'), $body['reason'] ?? null, $user);
                    } catch (UnknownOutcomeException) {
                        throw new HttpException(message: 'Pas de réponse claire du prestataire de paiement : le remboursement est peut-être parti. Vérifiez-le dans son tableau de bord avant toute autre action.', statusCode: StatusCode::BAD_GATEWAY, errorCode: 'payment_outcome_unknown');
                    } catch (PaymentException) {
                        throw new HttpException(message: 'Paystack did not take the refund. Nothing changed: try again in a moment.', statusCode: StatusCode::BAD_GATEWAY, errorCode: 'payment_gateway_error');
                    }
                }

                return new JsonResponse(['data' => $this->refunds->queue() + ['days' => $this->refunds->days()]], headers: ['Cache-Control' => 'no-store']);
            }
            if (str_contains($request->getUri()->getPath(), '/market/listings')) {
                if ($request->getAttribute('decision') !== null) {
                    $this->listings->decide((string) $request->getAttribute('lid'), (string) $request->getAttribute('decision'), $body['reason'] ?? null, $user);
                }

                return new JsonResponse(['data' => $this->listings->queue()], headers: ['Cache-Control' => 'no-store']);
            }
            $cid = $request->getAttribute('cid');
            if ($method === RequestMethod::POST->value) {
                $this->listings->addCategory($body['name'] ?? null, $body['parent_id'] ?? null);
            } elseif ($method === RequestMethod::PATCH->value) {
                $this->listings->renameCategory((string) $cid, $body['name'] ?? null);
            } elseif ($method === RequestMethod::DELETE->value) {
                $this->listings->removeCategory((string) $cid);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_listing');
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->listings->categories()], headers: ['Cache-Control' => 'no-store']);
    }
}
