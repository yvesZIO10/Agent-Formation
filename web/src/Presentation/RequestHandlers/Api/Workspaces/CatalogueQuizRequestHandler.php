<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\Catalogue;
use Learning\Application\LessonLocked;
use Learning\Application\QuizAttempts;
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
use RuntimeException;
use User\Domain\Entities\UserEntity;

/**
 * Taking the quiz of a course one may follow (lot 6, palier 3, PR 3): where
 * one stands, a new attempt, the attempt handed in. A passed quiz finishes
 * its lesson. A quiz of a course one may not read is a 404.
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/quiz', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/quiz/attempts', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/quiz/attempts/[uuid:aid]', method: RequestMethod::POST)]
class CatalogueQuizRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    private const REFUSALS = [
        'No attempt left.' => 'quiz_no_attempt_left',
        'This quiz has no question yet.' => 'quiz_empty',
        'This attempt is already handed in.' => 'quiz_attempt_closed',
    ];

    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private QuizAttempts $attempts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $course = $this->catalogue->find($request->getAttribute('kid'), $workspace, $user) ?? throw new NotFoundException(param: 'kid');
        $lesson = $this->lessonFor($course, $request, $user);
        if ($lesson === null || $lesson->getType() !== LessonEntity::QUIZ) {
            throw new NotFoundException(param: 'lid');
        }

        if ($request->getMethod() === RequestMethod::GET->value) {
            return new JsonResponse(['data' => $this->attempts->state($lesson, $user)], headers: ['Cache-Control' => 'no-store']);
        }
        try {
            if ($request->getAttribute('aid') === null) {
                $this->attempts->start($lesson, $user);
            } else {
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $answers = is_array($body['answers'] ?? null) ? $body['answers'] : [];
                $this->attempts->handIn($lesson, $user, (string) $request->getAttribute('aid'), $answers);
            }
        } catch (RuntimeException $refused) {
            throw new HttpException(
                message: $refused->getMessage(),
                statusCode: StatusCode::CONFLICT,
                errorCode: self::REFUSALS[$refused->getMessage()] ?? 'quiz_refused',
            );
        }
        // Opening it starts the course; passing it finishes its lesson.
        $this->catalogue->record($course, $lesson, $user, null, false);

        return new JsonResponse(
            ['data' => $this->attempts->state($lesson, $user), 'course' => $this->catalogue->view($course, $user)],
            headers: ['Cache-Control' => 'no-store'],
        );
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
