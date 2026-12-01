<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\PurchaseAccess;
use Learning\Application\Courses;
use Learning\Application\QuestionRefused;
use Learning\Application\Questions;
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
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * The questions of a course (lot 6, palier 5, PR 3). Whoever may read the course reads them; who is enrolled
 * asks and answers, and so does who builds the courses, who also finds there those left to answer.
 */
#[Route(path: '/[uuid:id]/questions', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]/answers', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]/answers/[uuid:aid]', method: RequestMethod::DELETE)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/questions/[uuid:qid]/accepted', method: RequestMethod::PUT)]
class QuestionsRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Catalogue $catalogue,
        private Questions $questions,
        private PurchaseAccess $purchases,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $kid = $request->getAttribute('kid');
        if ($kid === null) {
            $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

            return new JsonResponse(['object' => 'list', 'data' => $this->questions->open($workspace, $user)], headers: ['Cache-Control' => 'no-store']);
        }

        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $role = $this->ac->roleOf($user, $workspace);
        $builds = $role !== null && $role !== WorkspaceMembershipRole::LEARNER;
        // Who builds the courses answers an archived one too, enrolled or not.
        $course = $builds ? $this->courses->find(CourseEntity::class, $kid, $workspace) : $this->catalogue->find($kid, $workspace, $user);
        // A buyer of the market place reaches the forum when the sheet of sale opens it (lot 6, palier 6, PR 3).
        if (!$course instanceof CourseEntity || ($role === null && !$this->purchases->communityOpen($course))) {
            throw new NotFoundException(param: 'kid');
        }
        $qid = $request->getAttribute('qid');
        $method = $request->getMethod();
        $body = json_decode((string) json_encode($request->getParsedBody()), true);
        $body = is_array($body) ? $body : [];

        try {
            if ($method !== RequestMethod::GET->value && !$builds && !$this->questions->follows($course, $user)) {
                throw new QuestionRefused('Start the course to ask or answer a question.');
            }
            if ($qid === null) {
                if ($method === RequestMethod::POST->value) {
                    return new JsonResponse(['data' => $this->questions->ask($course, $user, $body)], StatusCode::CREATED);
                }
                $params = $request->getQueryParams();

                return new JsonResponse(['object' => 'list', 'data' => $this->questions->of(
                    $course,
                    $user,
                    is_string($params['lesson'] ?? null) ? $params['lesson'] : null,
                    is_string($params['q'] ?? null) ? $params['q'] : null,
                )], headers: ['Cache-Control' => 'no-store']);
            }
            $path = $request->getUri()->getPath();
            $aid = $request->getAttribute('aid');
            if ($method === RequestMethod::DELETE->value) {
                if (is_string($aid) && $aid !== '') {
                    $this->questions->deleteAnswer($course, (string) $qid, $aid, $user, $builds);
                } else {
                    $this->questions->deleteQuestion($course, (string) $qid, $user, $builds);

                    return new EmptyResponse();
                }
            } elseif (str_ends_with($path, '/answers')) {
                $this->questions->answer($course, (string) $qid, $user, $body['body'] ?? null);
            } elseif (str_ends_with($path, '/accepted')) {
                $this->questions->accept($course, (string) $qid, $body['answer'] ?? null, $user, $builds);
            }
        } catch (QuestionRefused $refused) {
            throw new HttpException(message: $refused->getMessage(), statusCode: StatusCode::FORBIDDEN, errorCode: 'question_not_allowed');
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(message: $invalid->getMessage(), statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_question');
        }

        $thread = $this->questions->thread($course, (string) $qid, $user, $builds) ?? throw new NotFoundException(param: 'qid');

        return new JsonResponse(['data' => $thread], headers: ['Cache-Control' => 'no-store']);
    }
}
