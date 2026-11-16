<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Learning\Application\Purchases;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The way back from Paystack after a purchase of the market place (lot 6, palier 6, PR 3). What the URL says proves
 * nothing: the purchase is read from Paystack, then the buyer lands on My purchases, told how it went.
 */
#[Route(path: '/purchase-callback/[uuid:id]', method: RequestMethod::GET)]
class PurchaseCallbackRequestHandler extends AbstractRequestHandler implements RequestHandlerInterface
{
    public function __construct(private Purchases $purchases)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $status = $this->purchases->settle((string) $request->getAttribute('id')) ?? 'unknown';
        } catch (PaymentException) {
            // Paystack said nothing: its webhook settles it later.
            $status = Purchases::PENDING;
        }

        return new RedirectResponse('/formations/mes-achats?payment=' . rawurlencode($status));
    }
}
