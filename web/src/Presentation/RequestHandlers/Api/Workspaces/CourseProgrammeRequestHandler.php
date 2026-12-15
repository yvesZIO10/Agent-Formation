<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Application\Services\Credits;
use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Application\Quizzes;
use Learning\Application\QuizAttempts;
use Learning\Application\QuizWriter;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\CourseSectionEntity;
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
 * The programme of a course (lot 6, palier 1): its sections, their lessons,
 * the files joined to a lesson, the quiz of a quiz lesson for its editor, and the order of the whole after a drag. Every answer is the course with
 * its programme, as the builder shows it. A section or a lesson is found
 * under its course only: one of another course is not there.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/programme', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/sections', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]/lessons', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/sections/[uuid:nid]/quiz-draft', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/quiz', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/quiz/check', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/resources', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/resources/[uuid:xid]', method: RequestMethod::DELETE)]
class CourseProgrammeRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Quizzes $quizzes,
        private QuizWriter $writer,
        private QuizAttempts $attempts,
        private Credits $credits,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $method = $request->getMethod();
        $path = $request->getUri()->getPath();

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace)
            ?? throw new NotFoundException(param: 'kid');
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];
        $title = is_string($body['title'] ?? null) ? $body['title'] : '';

        $section = null;
        if ($request->getAttribute('nid') !== null) {
            $section = $this->courses->find(CourseSectionEntity::class, $request->getAttribute('nid'), $workspace);
            if ($section === null || !$section->getCourse()->getId()->equals($course->getId())) {
                throw new NotFoundException(param: 'nid');
            }
        }
        $lesson = null;
        if ($request->getAttribute('lid') !== null) {
            $lesson = $this->courses->find(LessonEntity::class, $request->getAttribute('lid'), $workspace);
            if ($lesson === null || !$lesson->getSection()->getCourse()->getId()->equals($course->getId())) {
                throw new NotFoundException(param: 'lid');
            }
        }

        // The quiz with its right answers, for its editor: who builds the course only.
        if ($lesson !== null && str_ends_with($path, '/quiz/check')) {
            if ($lesson->getType() !== LessonEntity::QUIZ) {
                throw new NotFoundException(param: 'lid');
            }
            // The preview of the creator: marked as an attempt of a learner, nothing kept.
            $quiz = $this->quizzes->of($lesson);
            [$correction, $score] = $this->attempts->mark($quiz, is_array($body['answers'] ?? null) ? $body['answers'] : []);

            return new JsonResponse(['data' => ['score_percent' => $score, 'passed' => $score >= $quiz->getPassPercent(), 'correction' => $correction]]);
        }
        if ($lesson !== null && str_ends_with($path, '/quiz')) {
            if ($lesson->getType() !== LessonEntity::QUIZ) {
                throw new NotFoundException(param: 'lid');
            }
            return new JsonResponse(['data' => $this->quizzes->view($lesson)]);
        }

        // Questions written by the AI from the lessons before the quiz (`lesson`) or before the end of
        // the section, for its editor: nothing is kept until the creator saves.
        if ($section !== null && str_ends_with($path, '/quiz-draft')) {
            if ($workspace->getEntitledSubscription() === null) {
                throw new HttpException(
                    message: 'This company has no active subscription.',
                    statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                    errorCode: 'subscription_required',
                );
            }
            $this->credits->assertCanConsume($workspace, null, $user->getId());
            $before = null;
            if (isset($body['lesson'])) {
                $before = $this->courses->find(LessonEntity::class, $body['lesson'], $workspace);
                if ($before === null || !$before->getSection()->getId()->equals($section->getId())) {
                    throw new NotFoundException(param: 'lesson');
                }
            }
            try {
                return new JsonResponse(['data' => ['questions' => $this->writer->draft($section, $before)]]);
            } catch (FeatureNotIncludedException $e) {
                return (new JsonResponse(
                    ['message' => $e->getMessage(), 'code' => 'feature_not_included'],
                    StatusCode::FORBIDDEN,
                ))->withHeader('Cache-Control', 'no-store, private');
            } catch (InvalidArgumentException $invalid) {
                throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_programme');
            } catch (RuntimeException $failed) {
                throw new HttpException(message: $failed->getMessage(), statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'quiz_not_written');
            }
        }

        try {
            $delete = $method === RequestMethod::DELETE->value;
            $order = is_array($body['sections'] ?? null) ? $body['sections'] : [];
            if (str_ends_with($path, '/programme')) {
                $view = $this->courses->arrange($course, $order);
            } elseif ($lesson !== null && $request->getAttribute('xid') !== null) {
                $resource = $this->courses->resource($request->getAttribute('xid'), $lesson) ?? throw new NotFoundException(param: 'xid');
                $view = $this->courses->removeResource($resource);
            } elseif ($lesson !== null && str_ends_with($path, '/resources')) {
                $view = $this->courses->addResource($lesson, $body['file_id'] ?? null);
            } elseif ($lesson !== null) {
                $view = $delete ? $this->courses->removeLesson($lesson) : $this->courses->editLesson($lesson, $body);
            } elseif ($section !== null && str_ends_with($path, '/lessons')) {
                $view = $this->courses->addLesson($section, $body);
            } elseif ($section !== null) {
                $view = $delete ? $this->courses->removeSection($section) : $this->courses->renameSection($section, $title);
            } else {
                $view = $this->courses->addSection($course, $title);
            }
        } catch (FeatureNotIncludedException $e) {
            return (new JsonResponse(
                ['message' => $e->getMessage(), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            ))->withHeader('Cache-Control', 'no-store, private');
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_programme',
            );
        }

        return new JsonResponse(['data' => $view], $method === RequestMethod::POST->value ? StatusCode::CREATED : StatusCode::OK);
    }
}
