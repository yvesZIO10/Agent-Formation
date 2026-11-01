<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Stat\Application\Commands\TrackProductEventsCommand;
use Stat\Domain\ValueObjects\ProductEventAttribute;
use Stat\Domain\ValueObjects\ProductEventModule;
use Stat\Domain\ValueObjects\ProductEventName;

/**
 * Records anonymous product events (B9.1). The whole privacy contract of
 * docs/ANALYTICS_EVENTS.md is enforced here: whitelisted names and modules,
 * attribute character set, bounded batch size — whatever the client sends.
 *
 * @SuppressWarnings(PHPMD.StaticAccess) enum lookups have no instance form
 */
#[Route(path: '/product-events', method: RequestMethod::POST)]
class ProductEventsApi extends Api implements RequestHandlerInterface
{
    private const MAX_EVENTS = 25;

    public function __construct(
        private Validator $validator,
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, [
            'events' => 'required|array',
        ]);

        $payload = (object) ($request->getParsedBody() ?: []);
        $incoming = is_array($payload->events ?? null) ? $payload->events : [];

        $events = [];
        foreach (array_slice(array_values($incoming), 0, self::MAX_EVENTS) as $event) {
            $event = is_array($event) ? $event : (array) $event;
            $name = ProductEventName::tryFrom((string) ($event['name'] ?? ''));

            if ($name === null) {
                continue;
            }

            // A rejected attribute or module degrades to an empty value: the
            // journey step still counts, the suspicious dimension does not.
            $events[] = [
                'name' => $name,
                'module' => ProductEventModule::sanitize($event['module'] ?? null),
                'attribute' => ProductEventAttribute::sanitize($event['attribute'] ?? null),
            ];
        }

        $accepted = 0;
        if ($events !== []) {
            $accepted = (int) $this->dispatcher->dispatch(
                new TrackProductEventsCommand($events)
            );
        }

        return new JsonResponse([
            'ok' => true,
            'accepted' => $accepted,
        ]);
    }
}
