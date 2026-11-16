<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Announcements;
use Learning\Application\Catalogue;
use Learning\Application\PurchaseAccess;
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
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The announcements of a course (lot 6, palier 5, PR 1). Who builds the courses writes, edits and removes them;
 * whoever may read the course reads them, through the catalogue.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/announcements', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/announcements', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/announcements/[uuid:aid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/announcements/[uuid:aid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/announcements', method: RequestMethod::GET)]
class AnnouncementsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Catalogue $catalogue,
        private Announcements $announcements,
        private PurchaseAccess $purchases,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $kid = $request->getAttribute('kid');

        if (str_contains($request->getUri()->getPath(), '/catalogue/')) {
            $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
            $course = $this->catalogue->find($kid, $workspace, $user) ?? throw new NotFoundException(param: 'kid');
            // A buyer of the market place reads them when the sheet of sale opens them (lot 6, palier 6, PR 3).
            $reads = $this->ac->roleOf($user, $workspace) !== null || $this->purchases->communityOpen($course);

            return new JsonResponse(['object' => 'list', 'data' => $reads ? $this->announcements->of($course) : []], headers: ['Cache-Control' => 'no-store']);
        }

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $course = $this->courses->find(CourseEntity::class, $kid, $workspace);
        if (!$course instanceof CourseEntity) {
            throw new NotFoundException(param: 'kid');
        }
        $aid = $request->getAttribute('aid');
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if ($aid !== null) {
                if ($this->announcements->find($course, (string) $aid) === null) {
                    throw new NotFoundException(param: 'aid');
                }
                if ($request->getMethod() === RequestMethod::DELETE->value) {
                    $this->announcements->remove($course, (string) $aid);

                    return new EmptyResponse();
                }

                return new JsonResponse(['data' => $this->announcements->edit($course, (string) $aid, $body)]);
            }
            if ($request->getMethod() === RequestMethod::POST->value) {
                return new JsonResponse(['data' => $this->announcements->post($course, $user, $body)], StatusCode::CREATED);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_announcement');
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->announcements->of($course)], headers: ['Cache-Control' => 'no-store']);
    }
}
