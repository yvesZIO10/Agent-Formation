<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;

final class WatchCollectionResponder
{
    /**
     * @param array{page:int,limit:int,offset:int} $page
     */
    public function respond(
        WatchCollectionSelection $selection,
        array $page,
    ): ResponseInterface {
        $resource = new ListResource(meta: ['meta' => [
            'page' => $page['page'],
            'limit' => $page['limit'],
            'total' => $selection->repository->count(),
        ] + $selection->meta]);
        $resourceClass = $selection->resourceClass;
        $entities = $selection->repository->slice(
            $page['offset'],
            $page['limit'],
        );

        foreach ($entities as $entity) {
            $resource->pushData(new $resourceClass($entity));
        }

        return new JsonResponse($resource);
    }
}
