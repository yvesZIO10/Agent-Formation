<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Reports;

use DateTime;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Exception;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Stat\Application\Commands\ListProductEventsCommand;

/**
 * Daily product-event aggregates for the funnel comparisons of B9.1
 * (docs/ANALYTICS_EVENTS.md). Same date handling as DatasetApi.
 */
#[Route(path: '/product-events', method: RequestMethod::GET)]
class ProductEventsDatasetApi extends ReportsApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $params = $request->getQueryParams();

        $endDate = new DateTime();
        $startDate = new DateTime('-30 days');

        if (isset($params['start'])) {
            try {
                $startDate = new DateTime($params['start']);
            } catch (Exception) {
                // Invalid start date format, keep the default
            }
        }

        if (isset($params['end'])) {
            try {
                $endDate = new DateTime($params['end']);
            } catch (Exception) {
                // Invalid end date format, keep the default
            }
        }

        $startDate->setTime(0, 0, 0);
        $endDate->setTime(0, 0, 0);

        if ($startDate > $endDate) {
            [$startDate, $endDate] = [$endDate, $startDate];
        }

        $dataset = $this->dispatcher->dispatch(
            new ListProductEventsCommand($startDate, $endDate)
        );

        return new JsonResponse(iterator_to_array($dataset, false));
    }
}
