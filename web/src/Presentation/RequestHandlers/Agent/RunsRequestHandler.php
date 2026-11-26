<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Agent;

use Agent\Application\ForbiddenActions;
use Agent\Application\MediaAssets;
use Agent\Application\TutorialReplays;
use Agent\Application\WorkstationAudit;
use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\AgentRunKind;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\AgentRunResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;

/**
 * Takes a request, only one of the person who paired the workstation. The
 * status moves by a conditional UPDATE: of two of their workstations only one
 * gets it. Its kind follows from the request, so nothing
 * records a scenario that a person has not validated.
 */
#[Route(path: '/runs', method: RequestMethod::POST)]
class RunsRequestHandler extends WorkstationApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private Validator $validator,
        private WorkstationAudit $audit,
        private ForbiddenActions $forbidden,
        private MediaAssets $media,
        private TutorialReplays $replays,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $payload = $this->payload($request);
        $this->validator->validate($payload, ['request_id' => 'required|uuid']);

        $training = $this->em->find(TrainingRequestEntity::class, new Id($payload['request_id']));
        if (!$training instanceof TrainingRequestEntity) {
            throw new NotFoundException(param: 'request_id');
        }

        $owner = $this->workstation($request)->getUser();
        $mine = $owner !== null && $training->getRequestedBy()?->getId()->equals($owner->getId()) === true;

        $kind = $training->getStatus()->nextRun();
        // A retouch goes to the workstation that filmed: the OpenScreen project is there, and only there.
        if ($kind === AgentRunKind::RETOUCH && $this->media->filmedOn($training) !== (string) $this->workstation($request)->getId()) {
            $mine = false;
        }
        $taken = $mine && $kind !== null && $this->em->getConnection()->executeStatement(
            'UPDATE training_request SET status = ? WHERE id = ? AND status = ?',
            [$kind->requestStatus()->value, $training->getId()->getValue()->getBytes(), $training->getStatus()->value],
            [ParameterType::STRING, ParameterType::BINARY, ParameterType::STRING],
        ) === 1;

        if (!$taken) {
            throw new HttpException(
                message: 'This request is not waiting for a run.',
                statusCode: StatusCode::CONFLICT,
                param: 'request_id',
                errorCode: 'request_not_available',
            );
        }

        $this->em->refresh($training);
        $run = new AgentRunEntity($this->workstation($request), $training, $kind);
        $this->em->persist($run);
        $this->audit->record($this->workstation($request), 'agent.run.started', 'agent_run', (string) $run->getId(), metadata: ['kind' => $kind->value]);

        $forbidden = $this->forbidden->of($training->getWorkspace(), $training->getSoftware());
        $replay = $this->replays->payloadForRun($training, $kind);

        return new JsonResponse(
            new AgentRunResource(
                $run,
                $forbidden,
                $kind === AgentRunKind::RETOUCH ? $this->media->retouchOf($training) : null,
                $replay,
            ),
            StatusCode::CREATED,
        );
    }
}
