<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\LessonLocked;
use Learning\Application\LessonNotes;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\EmptyResponse;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;

/**
 * The personal notes of a course (lot 6, palier 2), for every member who may
 * read it: one's own notes only. Another's note, a draft, or a course of
 * another company is a 404.
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/notes', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/notes', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/notes/[uuid:nid]', method: RequestMethod::PATCH)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/notes/[uuid:nid]', method: RequestMethod::DELETE)]
class LessonNotesRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private LessonNotes $notes,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $course = $this->catalogue->find($request->getAttribute('kid'), $workspace, $user) ?? throw new NotFoundException(param: 'kid');
        $body = (object) $request->getParsedBody();

        try {
            if ($request->getAttribute('lid') !== null) {
                $lesson = $this->lessonFor($course, $request, $user) ?? throw new NotFoundException(param: 'lid');

                return new JsonResponse(['data' => $this->notes->add($lesson, $user, $body->body ?? null, $body->at_ms ?? null)], StatusCode::CREATED);
            }
            if ($request->getAttribute('nid') !== null) {
                $note = $this->notes->find($course, $user, (string) $request->getAttribute('nid')) ?? throw new NotFoundException(param: 'nid');
                if ($request->getMethod() === RequestMethod::DELETE->value) {
                    $this->notes->remove($note);

                    return new EmptyResponse();
                }

                return new JsonResponse(['data' => $this->notes->rewrite($note, $body->body ?? null)]);
            }
        } catch (InvalidArgumentException $invalid) {
            throw new ValidationException($invalid->getMessage(), 'body');
        }

        return new JsonResponse(['object' => 'list', 'data' => $this->notes->of($course, $user)], headers: ['Cache-Control' => 'no-store']);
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
