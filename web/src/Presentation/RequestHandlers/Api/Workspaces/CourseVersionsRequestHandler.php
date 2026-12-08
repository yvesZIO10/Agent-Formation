<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Application\CourseVersions;
use Learning\Domain\Entities\CourseEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 14, PR 14.1: Course versioning (Minor / Major), Brief C16 freshness,
 * and learner pending Delta Recertification endpoints.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/versions', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/versions', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/deltas', method: RequestMethod::GET)]
class CourseVersionsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private CourseVersions $versions,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();

        // Learner endpoint: GET .../catalogue/deltas
        if (str_ends_with($path, '/catalogue/deltas')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));

            return new JsonResponse(
                ['data' => $this->versions->pendingDeltasForUser($workspace, $user)],
                headers: ['Cache-Control' => 'no-store'],
            );
        }

        // Creator endpoints: GET / POST .../courses/{kid}/versions
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace)
            ?? throw new NotFoundException(param: 'kid');

        if ($request->getMethod() === RequestMethod::GET->value) {
            return new JsonResponse(
                ['data' => $this->versions->history($course)],
                headers: ['Cache-Control' => 'no-store'],
            );
        }

        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $payload = is_array($body) ? $body : [];
        $kind = is_string($payload['kind'] ?? null) ? $payload['kind'] : 'minor';
        $changelog = is_string($payload['changelog'] ?? null) ? $payload['changelog'] : null;
        $changedIds = is_array($payload['changed_lesson_ids'] ?? null)
            ? array_values(array_filter($payload['changed_lesson_ids'], 'is_string'))
            : [];
        $dueDays = isset($payload['due_days']) && is_numeric($payload['due_days']) ? (int) $payload['due_days'] : 14;

        try {
            $result = $this->versions->publishVersion($course, $user, $kind, $changelog, $changedIds, $dueDays);

            return new JsonResponse(['data' => $result], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_course_version',
                previous: $e,
            );
        }
    }
}
