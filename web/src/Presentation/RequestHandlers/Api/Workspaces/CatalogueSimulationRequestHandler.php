<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\Courses;
use Learning\Application\LessonLocked;
use Learning\Application\Simulations;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 13, PR 13.2: Learner API for DemoBox Mirror Niveau 1 interactive simulations
 * (`LessonEntity::SIMULATION`): fetches the simulation manifest + workspace-scoped frame URLs,
 * and evaluates submitted attempts strictly server-side (updating Tracking, Certificates & xAPI).
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/simulation', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/simulation/attempts', method: RequestMethod::POST)]
class CatalogueSimulationRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private Courses $courses,
        private Simulations $simulations,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $isGet = $request->getMethod() === RequestMethod::GET->value;

        $course = $this->catalogue->find($request->getAttribute('kid'), $workspace, $user);
        $previewDraft = false;
        if ($course === null && $isGet) {
            $role = $this->ac->roleOf($user, $workspace);
            if ($role !== null && $role !== WorkspaceMembershipRole::LEARNER) {
                $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace);
                $previewDraft = $course !== null;
            }
        }
        if ($course === null) {
            throw new NotFoundException(param: 'kid');
        }

        $lesson = $previewDraft
            ? $this->findDraftLesson($course, (string) $request->getAttribute('lid'))
            : $this->lessonFor($course, $request, $user);
        if ($lesson === null || $lesson->getType() !== LessonEntity::SIMULATION) {
            throw new NotFoundException(param: 'lid');
        }

        try {
            if ($isGet) {
                $view = $this->simulations->viewForLearner($course, $lesson, $user);
                if (!$previewDraft) {
                    // Opening the simulation enrolls the learner & records xAPI `experienced`.
                    $this->catalogue->record($course, $lesson, $user, null, false);
                }

                return new JsonResponse(['data' => $view], headers: ['Cache-Control' => 'no-store']);
            }

            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $mode = is_array($body) && is_string($body['mode'] ?? null) ? $body['mode'] : 'evaluation';
            $stepResults = is_array($body) && is_array($body['steps'] ?? null) ? array_values($body['steps']) : [];

            $result = $this->simulations->submitAttempt($course, $lesson, $user, $mode, $stepResults);
            // Passing Evaluation mode finishes the lesson & triggers Certificates / xAPI course completion.
            $this->catalogue->record($course, $lesson, $user, null, false);

            return new JsonResponse(
                [
                    'data' => $result,
                    'course' => $this->catalogue->view($course, $user),
                ],
                headers: ['Cache-Control' => 'no-store'],
            );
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
                errorCode: 'invalid_simulation_request',
                previous: $e,
            );
        }
    }

    private function lessonFor(CourseEntity $course, ServerRequestInterface $request, UserEntity $user): ?LessonEntity
    {
        try {
            return $this->catalogue->lesson($course, (string) $request->getAttribute('lid'), $user);
        } catch (LessonLocked $locked) {
            throw new HttpException(
                message: $locked->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: $locked->scope === LessonLocked::COURSE ? 'course_locked' : 'lesson_locked',
                previous: $locked,
            );
        }
    }

    private function findDraftLesson(CourseEntity $course, string $lessonId): ?LessonEntity
    {
        foreach ($this->courses->lessons($course) as $candidate) {
            if ((string) $candidate->getId() === $lessonId) {
                return $candidate;
            }
        }

        return null;
    }
}
