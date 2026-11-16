<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\Courses;
use Learning\Application\Moderation;
use Learning\Domain\Entities\CourseEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * The moderation (lot 6, palier 5, PR 4). Whoever may read a course reports one of its messages; who builds the
 * courses reads the « À modérer » queue and hides, restores or keeps a message.
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/reports', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/moderation', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/moderation/[review|question|answer:kind]/[uuid:iid]/[hide|restore|keep:action]', method: RequestMethod::POST)]
class ModerationRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Catalogue $catalogue,
        private Moderation $moderation,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            $kid = $request->getAttribute('kid');
            if ($kid !== null) {
                $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
                $role = $this->ac->roleOf($user, $workspace);
                $course = $role !== null && $role !== WorkspaceMembershipRole::LEARNER
                    ? $this->courses->find(CourseEntity::class, $kid, $workspace)
                    : $this->catalogue->find($kid, $workspace, $user);
                if (!$course instanceof CourseEntity) {
                    throw new NotFoundException(param: 'kid');
                }
                $this->moderation->report($course, $user, $body);

                return new EmptyResponse();
            }

            $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
            if ($request->getAttribute('action') !== null) {
                $this->moderation->act($workspace, $user, (string) $request->getAttribute('kind'), (string) $request->getAttribute('iid'), (string) $request->getAttribute('action'), $body['reason'] ?? null);
            }

            return new JsonResponse(['data' => $this->moderation->queue($workspace)], headers: ['Cache-Control' => 'no-store']);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_report');
        }
    }
}
