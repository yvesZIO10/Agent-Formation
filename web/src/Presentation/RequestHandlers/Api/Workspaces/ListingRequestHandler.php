<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Application\Listings;
use Learning\Domain\Entities\CourseEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The sheet of sale of a course (lot 6, palier 6, PR 1). Who builds the courses prepares it; the owner or an
 * admin submits it to the super-admin, or takes it back.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/listing', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/listing', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/listing/[submit|take-back:action]', method: RequestMethod::POST)]
class ListingRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Listings $listings,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace);
        if (!$course instanceof CourseEntity) {
            throw new NotFoundException(param: 'kid');
        }
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];
        $manages = $this->ac->canManageWorkspace($user, $workspace);

        try {
            $action = $request->getAttribute('action');
            if ($action !== null) {
                if (!$manages) {
                    throw new HttpException(message: 'The owner or an admin puts a course on sale.', statusCode: StatusCode::FORBIDDEN, errorCode: 'listing_not_allowed');
                }
                $action === 'submit' ? $this->listings->submit($course) : $this->listings->takeBack($course);
            } elseif ($request->getMethod() === RequestMethod::PUT->value) {
                if (!$manages) {
                    throw new HttpException(message: 'The owner or an admin manages marketplace listings and pricing.', statusCode: StatusCode::FORBIDDEN, errorCode: 'listing_not_allowed');
                }
                $this->listings->save($course, $body);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_listing');
        }

        return new JsonResponse(['data' => $this->listings->of($course) + [
            'may_submit' => $manages,
            'categories' => $this->listings->categories(),
        ]], headers: ['Cache-Control' => 'no-store']);
    }
}
