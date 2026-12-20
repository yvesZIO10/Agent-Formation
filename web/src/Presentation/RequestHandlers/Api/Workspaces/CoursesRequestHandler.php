<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\PlanEntitlements;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Domain\Entities\CourseEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The courses of the company (lot 6, palier 1): the list, a new one, the
 * sheet of one and its state. For who makes the tutorials: a learner reads a
 * published course in its own space (palier 2), never here.
 */
#[Route(path: '/[uuid:id]/courses', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/duplicate', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/image', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/image', method: RequestMethod::DELETE)]
class CoursesRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_COURSES);
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if ($request->getAttribute('kid') === null) {
                // `?q=` or `?limit=`: a few courses found by their title, for a picker that must hold thousands.
                $asked = $request->getQueryParams();
                if ($method === RequestMethod::GET->value && (isset($asked['q']) || isset($asked['limit']))) {
                    return new JsonResponse(['object' => 'list'] + $this->courses->search(
                        is_string($asked['q'] ?? null) ? $asked['q'] : '',
                        is_numeric($asked['limit'] ?? null) ? (int) $asked['limit'] : 20,
                    ));
                }
                return $method === RequestMethod::GET->value
                    ? new JsonResponse(['object' => 'list', 'data' => $this->courses->all()])
                    : new JsonResponse(
                        ['data' => $this->courses->create($workspace, $user, is_string($body['title'] ?? null) ? $body['title'] : '')],
                        StatusCode::CREATED,
                    );
            }

            $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace)
                ?? throw new NotFoundException(param: 'kid');
            if (str_ends_with($request->getUri()->getPath(), '/duplicate')) {
                return new JsonResponse(['data' => $this->courses->duplicate($course, $user)], StatusCode::CREATED);
            }
            if (str_ends_with($request->getUri()->getPath(), '/image')) {
                $image = $request->getUploadedFiles()['image'] ?? null;
                $sent = $method === RequestMethod::POST->value;
                if ($sent && (!$image instanceof UploadedFileInterface || $image->getError() !== UPLOAD_ERR_OK)) {
                    throw new InvalidArgumentException('An image is expected.');
                }

                return new JsonResponse(['data' => $this->courses->illustrate(
                    $course,
                    $sent && $image instanceof UploadedFileInterface ? (string) $image->getStream() : null,
                )]);
            }
            if ($method === RequestMethod::DELETE->value) {
                $this->courses->remove($course);

                return new EmptyResponse();
            }

            return new JsonResponse(['data' => $method === RequestMethod::GET->value
                ? $this->courses->view($course)
                : $this->courses->edit($course, $user, $body)]);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_course',
            );
        }
    }
}
