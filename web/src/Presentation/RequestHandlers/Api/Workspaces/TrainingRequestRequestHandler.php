<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\TrainingRequestEntity;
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

/** A person validates or rejects a proposed scenario: no workstation can. */
#[Route(path: '/[uuid:id]/training-requests/[uuid:rid]', method: RequestMethod::PATCH)]
class TrainingRequestRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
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
            $request->getAttribute('id')
        );

        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('rid')));
        if (!$training instanceof TrainingRequestEntity) {
            throw new NotFoundException(param: 'rid');
        }

        $this->validator->validateRequest($request, [
            'decision' => 'required|in:validated,rejected',
        ]);

        /** @var object{decision:string} */
        $payload = $request->getParsedBody();

        if (!$training->decide($payload->decision === 'validated')) {
            throw new HttpException(
                message: 'This request has no scenario waiting for a decision.',
                statusCode: StatusCode::CONFLICT,
                errorCode: 'request_not_proposed',
            );
        }

        $this->audit->recordBestEffort(
            'agent.scenario.decided',
            'success',
            'user',
            (string) $user->getId(),
            'training_request',
            (string) $training->getId(),
            (string) $workspace->getId(),
            ['decision' => $payload->decision],
        );

        return new JsonResponse(new TrainingRequestResource($training));
    }
}
