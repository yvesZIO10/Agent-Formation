<?php

declare(strict_types=1);

namespace Presentation\Services;

use Easy\Http\Message\StatusCode;
use Presentation\Resources\Api\WatchResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Watch\Domain\Entities\WatchEntity;

final class WatchResponseFactory
{
    public function item(
        WatchEntity $watch,
        StatusCode $status = StatusCode::OK,
    ): ResponseInterface {
        return new JsonResponse(new WatchResource($watch), $status);
    }

    /**
     * @param iterable<mixed> $watches
     * @param array{page:int,limit:int,offset:int} $page
     */
    public function collection(
        iterable $watches,
        array $page,
        int $total,
    ): ResponseInterface {
        $resource = new ListResource(meta: ['meta' => [
            'page' => $page['page'],
            'limit' => $page['limit'],
            'total' => $total,
        ]]);

        foreach ($watches as $watch) {
            if ($watch instanceof WatchEntity) {
                $resource->pushData(new WatchResource($watch));
            }
        }

        return new JsonResponse($resource);
    }

    public function archived(): ResponseInterface
    {
        return new JsonResponse(['deleted' => true, 'status' => 'archived']);
    }
}
