<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\TrainingRequestConflict;
use Agent\Application\TutorialReplays;
use Agent\Application\WorkstationAudit;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Per-step comparison report sent by a workstation during a `replay_check` run (Lot 8):
 * classifies each chapter as unchanged, visual_change or broken so only impacted chapters
 * need to be re-filmed.
 */
#[Route(path: '/runs/[uuid:id]/replay-diff', method: RequestMethod::PUT)]
class ReplayDiffRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private TutorialReplays $replays,
        private WorkstationAudit $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        $payload = $this->payload($request);

        $steps = $payload['steps'] ?? null;
        if (!is_array($steps)) {
            throw new HttpException(
                message: 'Une liste de chapitres comparés (steps) est attendue.',
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'steps',
                errorCode: 'invalid_replay_diff',
            );
        }
        $detectedVersion = is_string($payload['detected_version'] ?? null) ? $payload['detected_version'] : null;

        try {
            $replay = $this->replays->recordDiff($run, $detectedVersion, $steps);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                param: 'steps',
                errorCode: 'invalid_replay_diff',
            );
        } catch (TrainingRequestConflict $conflict) {
            throw new HttpException(
                message: $conflict->getMessage(),
                statusCode: StatusCode::CONFLICT,
                errorCode: $conflict->reason,
            );
        }

        $this->audit->record(
            $this->workstation($request),
            'agent.replay.diff_reported',
            'tutorial_replay',
            (string) $replay->getId(),
            metadata: [
                'status' => $replay->getStatus(),
                'changed_steps' => $replay->getChangedSteps(),
                'target_version' => $replay->getTargetVersion(),
            ],
        );

        return new JsonResponse(['data' => $this->replays->view($replay)]);
    }
}
