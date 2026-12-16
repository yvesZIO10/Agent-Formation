<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\LearningPaths;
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

/**
 * The learning paths of the company (lot 6, palier 4), for who builds the
 * courses: the list, a new one, one with its courses, their order, its state.
 * A learner follows a published path in the catalogue, never here.
 */
#[Route(path: '/[uuid:id]/paths', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/paths', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/paths/[uuid:pid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/paths/[uuid:pid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/paths/[uuid:pid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/paths/[uuid:pid]/courses', method: RequestMethod::PUT)]
class LearningPathsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private LearningPaths $paths,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_PATHS);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if ($request->getAttribute('pid') === null) {
                return $method === RequestMethod::GET->value
                    ? new JsonResponse(['object' => 'list', 'data' => $this->paths->all()])
                    : new JsonResponse(['data' => $this->paths->create($workspace, $user, is_string($body['title'] ?? null) ? $body['title'] : '')], StatusCode::CREATED);
            }
            $path = $this->paths->find($request->getAttribute('pid'), $workspace) ?? throw new NotFoundException(param: 'pid');
            if (str_ends_with($request->getUri()->getPath(), '/courses')) {
                return new JsonResponse(['data' => $this->paths->arrange($path, is_array($body['courses'] ?? null) ? $body['courses'] : [])]);
            }
            if ($method === RequestMethod::DELETE->value) {
                $this->paths->remove($path);

                return new EmptyResponse();
            }

            return new JsonResponse(['data' => $method === RequestMethod::GET->value ? $this->paths->view($path) : $this->paths->edit($path, $body)]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_path');
        }
    }
}
