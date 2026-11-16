<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\Purchases;
use Learning\Application\Courses;
use Learning\Application\ReviewRefused;
use Learning\Application\Reviews;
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
 * The reviews of a course (lot 6, palier 5, PR 2). Whoever may read the course reads them, gives their own once
 * a lesson is finished, rewrites or removes it. Who builds the courses reads them and answers under each.
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/reviews', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/reviews', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/reviews', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/reviews', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/reviews/[uuid:rid]/reply', method: RequestMethod::PUT)]
class ReviewsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Catalogue $catalogue,
        private Reviews $reviews,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $kid = $request->getAttribute('kid');
        $method = $request->getMethod();
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if (str_contains($request->getUri()->getPath(), '/catalogue/')) {
                $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
                $course = $this->catalogue->find($kid, $workspace, $user) ?? throw new NotFoundException(param: 'kid');
                if ($method === RequestMethod::PUT->value) {
                    $this->reviews->save($course, $user, $body);
                } elseif ($method === RequestMethod::DELETE->value) {
                    $this->reviews->remove($course, $user);
                }

                // A buyer of the market place reads the reviews of the buyers only: those of the employees stay inside.
                return new JsonResponse(['data' => $this->reviews->of($course, $user, buyersOnly: $this->ac->roleOf($user, $workspace) === null)], headers: ['Cache-Control' => 'no-store']);
            }

            $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
            $course = $this->courses->find(CourseEntity::class, $kid, $workspace);
            if (!$course instanceof CourseEntity) {
                throw new NotFoundException(param: 'kid');
            }
            if ($request->getAttribute('rid') !== null) {
                $this->reviews->reply($course, (string) $request->getAttribute('rid'), $user, $body['reply'] ?? null);
            }

            return new JsonResponse(['data' => $this->reviews->of($course, $user)], headers: ['Cache-Control' => 'no-store']);
        } catch (ReviewRefused $refused) {
            throw new HttpException(message: $refused->getMessage(), statusCode: StatusCode::FORBIDDEN, errorCode: 'review_not_allowed');
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_review');
        }
    }
}
