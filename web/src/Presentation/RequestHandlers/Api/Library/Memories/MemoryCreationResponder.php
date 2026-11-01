<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library\Memories;

use Ai\Application\Services\Memory\MemorySaveResult;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\UnprocessableEntityException;
use Presentation\Resources\Api\MemoryResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;

/**
 * Maps the memory domain result to the stable HTTP contract.
 */
final class MemoryCreationResponder
{
    public function respond(
        MemorySaveResult $result,
    ): ResponseInterface {
        if ($result->status === MemorySaveResult::QUOTA_REACHED) {
            throw new UnprocessableEntityException(
                'Your memory is full. Delete a memory before adding another.',
            );
        }
        if (!$result->isPersisted() && $result->memory === null) {
            throw new ValidationException(
                'This memory is empty.',
                'content',
            );
        }

        return new JsonResponse(
            new MemoryResource($result->memory),
            $result->status === MemorySaveResult::CREATED
                ? StatusCode::CREATED
                : StatusCode::OK,
        );
    }
}
