<?php

declare(strict_types=1);

namespace Presentation\Services;

use DateTimeImmutable;
use Presentation\Resources\Api\WatchResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Watch\Domain\Entities\WatchEntity;

final class WatchOverviewResponseFactory
{
    /**
     * @param array{
     *     watches:iterable<mixed>,
     *     total:int,
     *     summary:array<string,int>,
     *     generated_at:DateTimeImmutable
     * } $result
     * @param array{page:int,limit:int,offset:int} $pagination
     */
    public function create(
        array $result,
        array $pagination,
    ): ResponseInterface {
        $generatedAt = $result['generated_at'];
        $resource = new ListResource(meta: ['meta' => [
            'page' => $pagination['page'],
            'limit' => $pagination['limit'],
            'total' => $result['total'],
            'has_more' => $pagination['offset'] + $pagination['limit']
                < $result['total'],
            'generated_at' => $generatedAt->format(DATE_ATOM),
            'summary' => $result['summary'],
        ]]);

        foreach ($result['watches'] as $watch) {
            if ($watch instanceof WatchEntity) {
                $resource->pushData(new WatchResource(
                    $watch,
                    $watch->getFolder()->getName(),
                    $generatedAt,
                ));
            }
        }

        return new JsonResponse($resource);
    }
}
