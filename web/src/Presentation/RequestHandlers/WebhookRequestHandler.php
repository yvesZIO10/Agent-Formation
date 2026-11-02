<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers;

use Billing\Infrastructure\Payments\Exceptions\GatewayNotFoundException;
use Billing\Infrastructure\Payments\Exceptions\WebhookException;
use Billing\Infrastructure\Payments\PaymentGatewayFactoryInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Route;
use Easy\Router\Priority;
use Presentation\Exceptions\NotFoundException;
use Presentation\Middlewares\ExceptionMiddleware;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

#[Middleware(ExceptionMiddleware::class)]
#[Route(path: '/webhooks/[:gateway]', method: RequestMethod::POST, priority: Priority::LOW)]
class WebhookRequestHandler implements RequestHandlerInterface
{
    public function __construct(
        private PaymentGatewayFactoryInterface $factory,
        private ContainerInterface $container,
        private WorkspaceScope $scope,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $gateway = $this->factory->create($request->getAttribute('gateway'));
        } catch (GatewayNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        // Handle the webhook request...
        $handler = $gateway->getWebhookHandler();

        if (is_string($handler)) {
            $handler = $this->container->get($handler);
        }

        try {
            // The provider names its subscription: no user, no current workspace.
            $this->scope->global(fn() => $handler->handle($request));
        } catch (WebhookException) {
            return new JsonResponse(
                [
                    'code' => 'invalid_webhook',
                    'error' => 'Webhook request was rejected.',
                ],
                StatusCode::BAD_REQUEST,
            );
        }

        // Paystack retries anything but a 200, a 204 included.
        return new EmptyResponse(StatusCode::OK);
    }
}
