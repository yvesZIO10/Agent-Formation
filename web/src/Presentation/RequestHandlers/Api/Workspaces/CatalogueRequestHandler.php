<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\LessonLocked;
use Learning\Application\WebinarFunnel;
use Learning\Application\Webinars;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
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
 * The catalogue of the company (lot 6, palier 2), for every member: the
 * courses one may follow, one of them, and « Start ». A draft, or a course
 * of another company, is a 404 as a course that does not exist.
 */
#[Route(path: '/[uuid:id]/catalogue', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/onboarding-agents', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/onboarding-agents/[uuid:wid]/launch', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/enrollment', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/progress', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/webinar/register', method: RequestMethod::POST)]
class CatalogueRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private WebinarFunnel $funnel,
        private Webinars $webinars,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $path = $request->getUri()->getPath();

        if (str_ends_with($path, '/catalogue/onboarding-agents')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
            $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';

            return new JsonResponse(
                ['object' => 'list', 'data' => $this->webinars->catalogueOnboardingAgents($workspace, $user, $wsRole)],
                headers: ['Cache-Control' => 'no-store'],
            );
        }

        if ($request->getAttribute('wid') !== null && $request->getMethod() === RequestMethod::POST->value && str_ends_with($path, '/launch')) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));
            $wsRole = $this->ac->roleOf($user, $workspace)?->value ?? 'learner';
            if (!$this->webinars->canMemberLaunch($workspace, (string) $request->getAttribute('wid'), $user, $wsRole)) {
                throw new HttpException(
                    message: 'Vous n’avez pas accès à cet agent.',
                    statusCode: StatusCode::FORBIDDEN,
                    errorCode: 'agent_access_denied',
                );
            }
            try {
                $registration = $this->funnel->registerLmsDirect($workspace, (string) $request->getAttribute('wid'), $user);
            } catch (InvalidArgumentException $e) {
                throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_onboarding_launch');
            }

            return new JsonResponse(['data' => $registration], StatusCode::CREATED, ['Cache-Control' => 'no-store']);
        }

        if ($request->getAttribute('kid') === null) {
            $this->ac->getGrantedWorkspace(Permission::WORKSPACE_READ, $user, $request->getAttribute('id'));

            return new JsonResponse(['object' => 'list', 'data' => $this->catalogue->all($user)]);
        }
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $course = $this->catalogue->find($request->getAttribute('kid'), $workspace, $user) ?? throw new NotFoundException(param: 'kid');
        if ($request->getAttribute('lid') !== null) {
            $lesson = $this->lessonFor($course, $request, $user) ?? throw new NotFoundException(param: 'lid');
            if ($request->getMethod() === RequestMethod::POST->value && str_ends_with($path, '/webinar/register')) {
                try {
                    $this->catalogue->prepareWebinarLessonRegistration($course, $lesson, $user);
                    $registration = $this->funnel->registerLmsDirect($workspace, (string) $lesson->getWebinarId(), $user);
                } catch (LessonLocked $locked) {
                    throw new HttpException(message: $locked->getMessage(), statusCode: StatusCode::FORBIDDEN, errorCode: 'course_locked');
                } catch (InvalidArgumentException $e) {
                    throw new HttpException(message: $e->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_webinar_registration');
                }

                return new JsonResponse(
                    ['data' => $registration, 'course' => $this->catalogue->view($course, $user)],
                    StatusCode::CREATED,
                    ['Cache-Control' => 'no-store'],
                );
            }
            $body = (object) $request->getParsedBody();
            $position = isset($body->position_ms) && is_numeric($body->position_ms) ? (int) $body->position_ms : null;
            $this->catalogue->record($course, $lesson, $user, $position, ($body->completed ?? false) === true);
        } elseif ($request->getMethod() === RequestMethod::POST->value) {
            try {
                $this->catalogue->enroll($course, $user);
            } catch (LessonLocked $locked) {
                throw new HttpException(message: $locked->getMessage(), statusCode: StatusCode::FORBIDDEN, errorCode: 'course_locked');
            }
        }

        return new JsonResponse(['data' => $this->catalogue->view($course, $user)], headers: ['Cache-Control' => 'no-store']);
    }

    /** A lesson of the course, refused while it is still closed to this person (progressive unlocking). */
    private function lessonFor(CourseEntity $course, ServerRequestInterface $request, UserEntity $user): ?LessonEntity
    {
        try {
            return $this->catalogue->lesson($course, (string) $request->getAttribute('lid'), $user);
        } catch (LessonLocked $locked) {
            throw new HttpException(message: $locked->getMessage(), statusCode: StatusCode::FORBIDDEN, errorCode: 'lesson_locked');
        }
    }
}
