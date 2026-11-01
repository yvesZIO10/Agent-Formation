<?php

declare(strict_types=1);

namespace Presentation\Services;

use Presentation\Resources\CountResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;

final class CountResponseFactory
{
    public function create(int $count): ResponseInterface
    {
        return new JsonResponse(new CountResource($count));
    }
}
