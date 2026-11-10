<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\TrainingRequestResource;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The oldest request with work to do, to explore or validated and to record,
 * among those of the person who paired this workstation.
 */
#[Route(path: '/requests/next', method: RequestMethod::GET)]
class NextRequestRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $owner = $this->workstation($request)->getUser();
        if ($owner === null) {
            return new EmptyResponse();
        }

        $next = $this->em->getRepository(TrainingRequestEntity::class)->findOneBy(
            // A validated request waits for the second click: only `recording_queued` is filmed.
            ['status' => TrainingRequestStatus::waitingForARun(), 'requestedBy' => $owner],
            ['createdAt' => 'ASC', 'id.value' => 'ASC'],
        );

        return $next === null ? new EmptyResponse() : new JsonResponse(new TrainingRequestResource($next));
    }
}
