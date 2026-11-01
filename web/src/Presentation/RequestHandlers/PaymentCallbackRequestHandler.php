<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Billing\Application\Services\OrderPaymentService;
use Billing\Domain\Exceptions\InvalidOrderStateException;
use Billing\Domain\Exceptions\OrderNotFoundException;
use Billing\Domain\Exceptions\PaymentBindingMismatchException;
use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\PaymentException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;

#[Route(path: '/payment-callback/[uuid:oid]/[:gateway]', method: RequestMethod::GET)]
#[Route(path: '/payment-callback/[uuid:oid]/[:gateway]', method: RequestMethod::POST)]
class PaymentCallbackRequestHandler extends AbstractRequestHandler implements
    RequestHandlerInterface
{
    public function __construct(
        private OrderPaymentService $payments,
        private LoggerInterface $logger,
        private WorkspaceScope $scope,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $orderId = (string) $request->getAttribute('oid');
        $gateway = (string) $request->getAttribute('gateway');
        $params = $request->getQueryParams();

        if ($request->getMethod() === RequestMethod::POST->value) {
            $body = $request->getParsedBody();
            if (is_object($body)) {
                $body = get_object_vars($body);
            }

            if (is_array($body)) {
                $params = [...$params, ...$body];
            }
        }

        try {
            // The return from the provider may arrive without a session.
            $this->scope->global(fn() => $this->payments->completeOnlinePayment(
                $orderId,
                $gateway,
                $params
            ));
        } catch (OrderNotFoundException) {
            return new RedirectResponse('/app');
        } catch (
            PaymentException
            | GatewayNotFoundException
            | InvalidOrderStateException
            | PaymentBindingMismatchException $error
        ) {
            // Provider errors and forged callbacks are intentionally opaque.
            // The receipt exposes the persisted order state, never success
            // inferred from callback parameters.
            $this->logger->warning('Payment callback rejected', [
                'order_id' => $orderId,
                'gateway' => $gateway,
                'reason' => $error->getMessage(),
            ]);
        } catch (Throwable $error) {
            $this->logger->error('Payment callback processing failed', [
                'order_id' => $orderId,
                'gateway' => $gateway,
                'exception' => $error,
            ]);
        }

        return new RedirectResponse(sprintf(
            '/app/billing/orders/%s/receipt',
            $orderId
        ));
    }
}
