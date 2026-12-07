<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Agent\Domain\ValueObjects\AgentRunStatus;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\TrainingRequestResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * Lot 11, PR 11.4 (C18): Human resume or cancel action for a paused training request
 * (`needs_code` or `needs_decision`), strictly isolated by workspace.
 */
#[Route(path: '/[uuid:id]/training-requests/[uuid:rid]/resume', method: RequestMethod::POST)]
class TrainingRequestResumeRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id'),
        );

        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('rid')));
        if (!$training instanceof TrainingRequestEntity || !$training->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'rid');
        }

        if (!$training->getStatus()->isPaused()) {
            throw new HttpException(
                message: 'This request is not paused.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'request_not_paused',
            );
        }

        $this->validator->validateRequest($request, [
            'action' => 'required|string|in:resume,cancel',
            'response' => 'nullable|string|max:2000',
            'reason' => 'nullable|string|max:500',
        ]);

        /** @var object{action:string,response?:?string,reason?:?string} */
        $payload = $request->getParsedBody();
        $action = $payload->action;

        $pausedRuns = $this->em->getRepository(AgentRunEntity::class)->findBy([
            'trainingRequest' => $training,
            'workspace' => $workspace,
            'status' => AgentRunStatus::PAUSED,
        ]);

        if ($action === 'resume') {
            $responseText = trim((string) ($payload->response ?? ''));
            if ($responseText === '') {
                throw new HttpException(
                    message: 'Please provide a code or decision to resume.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'response_required',
                );
            }
            $training->resumeFromHuman($responseText);
            foreach ($pausedRuns as $run) {
                $run->resume();
            }
            $this->em->flush();

            $this->audit->recordBestEffort(
                'agent.run.resumed',
                'success',
                'user',
                (string) $user->getId(),
                'training_request',
                (string) $training->getId(),
                (string) $workspace->getId(),
                ['resume_from_step' => $training->getPauseStepIndex()],
            );

            return new JsonResponse(new TrainingRequestResource($training));
        }

        $reason = isset($payload->reason) && trim((string) $payload->reason) !== ''
            ? trim((string) $payload->reason)
            : null;
        $training->cancelPaused($reason);
        foreach ($pausedRuns as $run) {
            $run->finish(AgentRunStatus::STOPPED, $reason ?? 'Annulé pendant la pause.');
        }
        $this->em->flush();

        $this->audit->recordBestEffort(
            'agent.run.cancelled',
            'success',
            'user',
            (string) $user->getId(),
            'training_request',
            (string) $training->getId(),
            (string) $workspace->getId(),
        );

        return new JsonResponse(new TrainingRequestResource($training));
    }
}
