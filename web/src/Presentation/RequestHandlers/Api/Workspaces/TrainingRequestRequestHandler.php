<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Application\TrainingRequestConflict;
use Agent\Application\TrainingRequests;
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
use User\Domain\Entities\UserEntity;

/**
 * A person validates or rejects a proposed scenario, then starts its recording:
 * two separate decisions, and no workstation can take either.
 */
#[Route(path: '/[uuid:id]/training-requests/[uuid:rid]', method: RequestMethod::PATCH)]
class TrainingRequestRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private TrainingRequests $requests,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id')
        );

        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('rid')));
        if (!$training instanceof TrainingRequestEntity) {
            throw new NotFoundException(param: 'rid');
        }

        $this->validator->validateRequest($request, [
            'decision' => 'required|in:validated,rejected,recording',
        ]);

        /** @var object{decision:string} */
        $payload = $request->getParsedBody();

        try {
            match ($payload->decision) {
                'recording' => $this->requests->record($training, $user),
                default => $this->requests->decide($training, $user, $payload->decision === 'validated'),
            };
        } catch (TrainingRequestConflict $conflict) {
            throw new HttpException(
                message: $conflict->getMessage(),
                statusCode: StatusCode::CONFLICT,
                errorCode: $conflict->reason,
            );
        }

        return new JsonResponse(new TrainingRequestResource($training));
    }
}
