<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\WorkstationAudit;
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
 * What the agent did, gesture by gesture, into the signed ledger (criterion 6):
 * the action, the decision, its duration and the fingerprint of the screen.
 * Never a typed value nor a screenshot: the raw captures stay on the
 * workstation. The reduced previews of a rehearsal go to PreviewRequestHandler.
 */
#[Route(path: '/runs/[uuid:id]/events', method: RequestMethod::POST)]
class RunEventsRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    private const MAX_EVENTS = 100;

    public function __construct(
        private EntityManagerInterface $em,
        private Validator $validator,
        private WorkstationAudit $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        $payload = $this->payload($request);
        $this->validator->validate($payload, [
            'events' => 'required|array|max:' . self::MAX_EVENTS,
            'events.*.phase' => 'required|in:exploration,repetition,recording,replay_check,replay_chapters',
            'events.*.step' => 'required|integer|min:0',
            'events.*.action' => 'required|string|max:32',
            'events.*.decision' => 'required|string|max:64',
            'events.*.reason' => 'nullable|string|max:250',
            'events.*.duration_ms' => 'required|integer|min:0',
            'events.*.screenshot_sha256' => 'nullable|regex:/^[0-9a-f]{64}$/',
        ]);

        if (!$run->isRunning()) {
            throw new HttpException(
                message: 'This run is over.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'run_finished',
            );
        }

        $workstation = $this->workstation($request);
        foreach ($payload['events'] as $event) {
            $this->audit->record($workstation, 'agent.step', 'agent_run', (string) $run->getId(), metadata: [
                'phase' => $event['phase'],
                'step' => (int) $event['step'],
                'action' => $event['action'],
                'decision' => $event['decision'],
                'reason' => $event['reason'] ?? null,
                'duration_ms' => (int) $event['duration_ms'],
                'screenshot_sha256' => $event['screenshot_sha256'] ?? null,
            ]);
        }

        return new JsonResponse(['recorded' => count($payload['events'])]);
    }
}
