<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\MediaAssets;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\TrainingRequestStatus;
use Ai\Application\AgentLimits;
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
    public function __construct(private EntityManagerInterface $em, private MediaAssets $media, private AgentLimits $limits)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $ws = $this->workstation($request);
        $agentVer = trim($request->getHeaderLine('X-Agent-Version'));
        $agentOs = trim($request->getHeaderLine('X-Agent-Os'));
        if ($agentVer !== '' || $agentOs !== '') {
            $ws->recordHeartbeat(
                $agentVer !== '' ? $agentVer : null,
                $agentOs !== '' ? $agentOs : null,
            );
        }

        $owner = $ws->getUser();
        // Stopped, the agents take nothing new: what waits is given once they may work again.
        if ($owner === null || $this->limits->stoppedBy($ws->getWorkspace()->getId()) !== null) {
            return new EmptyResponse();
        }

        $waiting = $this->em->getRepository(TrainingRequestEntity::class)->findBy(
            // A validated request waits for the second click: only `recording_queued` is filmed.
            // Cloud-targeted requests never route to Windows workstations (Lot 12, PR 12.3).
            [
                'workspace' => $ws->getWorkspace(),
                'status' => TrainingRequestStatus::waitingForARun(),
                'requestedBy' => $owner,
                'executionTarget' => TrainingRequestEntity::EXECUTION_TARGET_WORKSTATION,
            ],
            ['createdAt' => 'ASC', 'id.value' => 'ASC'],
            20,
        );
        // A retouch waits for the workstation that filmed (23/11): another one skips it.
        $here = (string) $this->workstation($request)->getId();
        $next = null;
        foreach ($waiting as $candidate) {
            if ($candidate->getStatus() !== TrainingRequestStatus::RETOUCH_QUEUED || $this->media->filmedOn($candidate) === $here) {
                $next = $candidate;
                break;
            }
        }

        return $next === null ? new EmptyResponse() : new JsonResponse(new TrainingRequestResource($next));
    }
}
