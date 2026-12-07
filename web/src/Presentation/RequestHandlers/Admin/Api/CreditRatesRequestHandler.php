<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Billing\Application\Services\CreditRates;
use Billing\Application\Services\WorkspaceProfitability;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Option\Application\Commands\SaveOptionCommand;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

/**
 * The screen « Coûts et crédits » (crédit unifié, PR 2): GET reads the settings, every line, the plans and the
 * journal; PATCH changes the settings (`settings`) or one line (`key` with `cost_usd`, `margin` or `frozen`).
 */
#[Route(path: '/credit-rates', method: RequestMethod::GET)]
#[Route(path: '/credit-rates', method: RequestMethod::PATCH)]
class CreditRatesRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private CreditRates $rates,
        private Dispatcher $dispatcher,
        private ?WorkspaceProfitability $profitability = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if ($request->getMethod() === RequestMethod::GET->value) {
            return new JsonResponse([
                'settings' => $this->rates->settings(),
                'lines' => $this->rates->lines(),
                'plans' => $this->rates->plans(),
                'journal' => $this->rates->journalEntries(),
                'profitability' => $this->profitability?->summary() ?? [],
                'rate_alerts' => $this->profitability?->rateAlerts() ?? [],
            ], headers: ['Cache-Control' => 'no-store']);
        }

        /** @var UserEntity|null */
        $admin = $request->getAttribute(UserEntity::class);
        $userId = $admin === null ? null : (string) $admin->getId()->getValue();
        $body = (array) $request->getParsedBody();

        if (isset($body['settings'])) {
            $before = $this->rates->settings();
            $after = $before;
            foreach ((array) $body['settings'] as $field => $value) {
                if (!array_key_exists((string) $field, $before)) {
                    throw new ValidationException('This setting does not exist.', 'settings');
                }
                $after[$field] = self::number($value, 'settings.' . $field, $field !== 'default_margin');
            }
            $this->dispatcher->dispatch(new SaveOptionCommand('credits', json_encode($after, JSON_THROW_ON_ERROR)));
            $this->rates->journalSettings($before, $after, $userId);

            return new EmptyResponse();
        }

        if (!is_string($body['key'] ?? null)) {
            throw new ValidationException('Choose a line.', 'key');
        }
        $changes = [];
        if (array_key_exists('cost_usd', $body)) {
            $changes['cost_usd'] = $body['cost_usd'] === null ? null : self::number($body['cost_usd'], 'cost_usd', false);
        }
        if (array_key_exists('margin', $body)) {
            $changes['margin'] = $body['margin'] === null ? null : self::number($body['margin'], 'margin', false);
        }
        if (array_key_exists('frozen', $body)) {
            $changes['frozen'] = (bool) $body['frozen'];
        }
        try {
            $this->rates->change($body['key'], $changes, $userId);
        } catch (InvalidArgumentException $bad) {
            throw new ValidationException($bad->getMessage(), 'key');
        }

        return new EmptyResponse();
    }

    /** A number at zero or more; above zero when `positive`, and never above a billion. */
    private static function number(mixed $value, string $param, bool $positive): float
    {
        if (!is_numeric($value) || (float) $value < 0 || ($positive && (float) $value <= 0) || (float) $value > 1_000_000_000) {
            throw new ValidationException('This number is not valid.', $param);
        }

        return (float) $value;
    }
}
