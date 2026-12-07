<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\WorkstationAudit;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Lot 11, PR 11.4 (C18): Allows the executing workstation to pause its active run
 * (`needs_code` / `needs_decision`) at a specific step, and to poll the pause status
 * if the real-time SSE stream disconnected while waiting for the human.
 */
#[Route(path: '/runs/[uuid:id]/pause', method: RequestMethod::POST)]
#[Route(path: '/runs/[uuid:id]/pause', method: RequestMethod::GET)]
class RunPauseRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private Validator $validator,
        private WorkstationAudit $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        $tr = $run->getTrainingRequest();

        if ($request->getMethod() === RequestMethod::GET->value) {
            if ($run->isPaused() && $tr->getStatus()->isPaused()) {
                return new JsonResponse([
                    'state' => 'paused',
                    'pause' => $tr->getPauseState(false),
                ]);
            }
            if ($run->getStatus() === AgentRunStatus::RUNNING && $tr->getResumedAt() !== null) {
                $consumed = $tr->consumePauseResponse();
                $this->em->flush();
                if ($consumed !== null) {
                    return new JsonResponse([
                        'state' => 'resumed',
                        'response' => $consumed['response'],
                        'resume_from_step' => $consumed['resume_from_step'],
                    ]);
                }
            }
            if ($run->getStatus() === AgentRunStatus::STOPPED) {
                return new JsonResponse(['state' => 'cancelled']);
            }

            return new JsonResponse(['state' => $run->getStatus()->value]);
        }

        if (!$run->isRunning()) {
            throw new HttpException(
                message: 'This run is over.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'run_finished',
            );
        }

        $payload = $this->payload($request);
        $this->validator->validate($payload, [
            'kind' => 'required|string|in:needs_code,needs_decision',
            'prompt' => 'required|string|max:2000',
            'step_index' => 'nullable|integer|min:0|max:1000',
            'step_label' => 'nullable|string|max:180',
            'options' => 'nullable|array',
        ]);

        $options = null;
        if (isset($payload['options']) && is_array($payload['options'])) {
            $options = array_values(array_filter(
                array_map(static fn(mixed $v): string => is_scalar($v) ? trim((string) $v) : '', $payload['options']),
                static fn(string $s): bool => $s !== '',
            ));
        }

        $ok = $tr->pauseForHuman(
            (string) $payload['kind'],
            (string) $payload['prompt'],
            isset($payload['step_index']) ? (int) $payload['step_index'] : null,
            isset($payload['step_label']) ? (string) $payload['step_label'] : null,
            $options,
        );
        if (!$ok) {
            throw new HttpException(
                message: 'This request cannot be paused in its current state.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'cannot_pause',
            );
        }

        $run->pause();
        $this->em->flush();

        $this->audit->record(
            $this->workstation($request),
            'agent.run.paused',
            'agent_run',
            (string) $run->getId(),
            metadata: [
                'kind' => (string) $payload['kind'],
                'step_index' => $tr->getPauseStepIndex(),
            ],
        );

        return new JsonResponse([
            'run_id' => (string) $run->getId(),
            'status' => $tr->getStatus()->value,
            'pause' => $tr->getPauseState(false),
        ]);
    }
}
