<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\ScenarioPreviews;
use Agent\Application\TutorialReplays;
use Agent\Application\WorkstationAudit;
use Agent\Domain\ValueObjects\AgentRunKind;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Conversation\Application\ConversationNotes;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\AgentRunResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The end of a run, as the agent reports it. The duration is the server's. */
#[Route(path: '/runs/[uuid:id]', method: RequestMethod::PATCH)]
class RunRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private Validator $validator,
        private WorkstationAudit $audit,
        private ConversationNotes $notes,
        private ScenarioPreviews $previews,
        private TutorialReplays $replays,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);

        $payload = $this->payload($request);
        $this->validator->validate($payload, [
            'status' => 'required|in:succeeded,failed,stopped,postponed',
            'reason' => 'nullable|string|max:500',
        ]);

        if (!$run->isRunning()) {
            throw new HttpException(
                message: 'This run is over.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'run_finished',
            );
        }

        $run->finish(AgentRunStatus::from($payload['status']), $payload['reason'] ?? null);
        $run->getTrainingRequest()->clearPauseState();
        $this->replays->onRunEnded($run, $payload['reason'] ?? null);
        $this->audit->record(
            $this->workstation($request),
            'agent.run.finished',
            'agent_run',
            (string) $run->getId(),
            metadata: ['status' => $payload['status'], 'duration_seconds' => $run->getDurationSeconds()],
        );
        $this->notes->runEnded($run, $payload['reason'] ?? null);
        // Filmed, or failed to be: the video takes over, the previews go.
        if ($run->getKind() === AgentRunKind::RECORDING && $run->getStatus() !== AgentRunStatus::POSTPONED) {
            $this->previews->eraseAll($run->getTrainingRequest());
        }

        return new JsonResponse(new AgentRunResource($run));
    }
}
