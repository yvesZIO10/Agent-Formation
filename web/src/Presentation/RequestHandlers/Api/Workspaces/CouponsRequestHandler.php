<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Coupons;
use Learning\Application\Courses;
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
 * The coupons of a course on sale (lot 6, palier 6, PR 6), made and removed by who prepares its sheet of sale.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/listing/coupons', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/listing/coupons', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/listing/coupons/[uuid:cid]', method: RequestMethod::DELETE)]
class CouponsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Coupons $coupons,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $permission = $method === RequestMethod::GET->value
            ? Permission::TRAINING_REQUEST
            : Permission::WORKSPACE_MANAGE;
        $workspace = $this->ac->getGrantedWorkspace($permission, $user, $request->getAttribute('id'));
        $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace);
        if (!$course instanceof CourseEntity) {
            throw new NotFoundException(param: 'kid');
        }
        try {
            if ($method === RequestMethod::POST->value) {
                $this->coupons->add($course, $this->payload($request));
            } elseif ($method === RequestMethod::DELETE->value) {
                $this->coupons->remove($course, (string) $request->getAttribute('cid'));
            }
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_coupon');
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->coupons->of($course)], headers: ['Cache-Control' => 'no-store']);
    }
}
