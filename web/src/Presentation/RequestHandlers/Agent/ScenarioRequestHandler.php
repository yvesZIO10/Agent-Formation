<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\ScenarioPreviews;
use Agent\Application\WorkstationAudit;
use Conversation\Application\ConversationNotes;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\TrainingRequestResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** The scenario an exploration proposes, for a person to decide on. */
#[Route(path: '/runs/[uuid:id]/scenario', method: RequestMethod::PUT)]
class ScenarioRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkstationAudit $audit,
        private ConversationNotes $notes,
        private ScenarioPreviews $previews,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $run = $this->ownRun($this->em, $request);
        $scenario = $this->payload($request)['scenario'] ?? null;

        if (!is_array($scenario) || $scenario === []) {
            throw new HttpException(
                message: 'A scenario is required.',
                statusCode: StatusCode::BAD_REQUEST,
                param: 'scenario',
            );
        }

        $training = $run->getTrainingRequest();

        if (!$run->isRunning() || !$training->propose($scenario)) {
            throw new HttpException(
                message: 'This run has no scenario to propose.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'scenario_not_expected',
            );
        }

        $this->audit->record($this->workstation($request), 'agent.scenario.proposed', 'training_request', (string) $training->getId());
        if ($training->getCurrentScenario() !== null) {
            $this->previews->attach($run, $training->getCurrentScenario());
        }
        $this->notes->proposed($training);

        return new JsonResponse(new TrainingRequestResource($training));
    }
}
