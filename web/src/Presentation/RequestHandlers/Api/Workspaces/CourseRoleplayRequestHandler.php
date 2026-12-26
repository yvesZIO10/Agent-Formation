<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Courses;
use Learning\Application\Roleplays;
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
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;

/**
 * Lot 17, PR 17.1: Creator API endpoints for AI Oral Roleplay lessons (`LessonEntity::ROLEPLAY`):
 * - `GET  /[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/roleplay` (read full scenario & rubric)
 * - `PUT  /[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/roleplay` (save scenario & rubric)
 * - `POST /[uuid:id]/courses/[uuid:kid]/roleplay-draft` (generate unsaved draft from workspace SOP)
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/roleplay', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/lessons/[uuid:lid]/roleplay', method: RequestMethod::PUT)]
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/roleplay-draft', method: RequestMethod::POST)]
class CourseRoleplayRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private Roleplays $roleplays,
        private EntityManagerInterface $em,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));
        $courseId = (string) $request->getAttribute('kid');
        $course = $this->courses->find(CourseEntity::class, $courseId, $workspace);
        if ($course === null) {
            throw new NotFoundException(param: 'kid');
        }

        $path = $request->getUri()->getPath();
        $method = $request->getMethod();

        try {
            if (str_ends_with($path, '/roleplay-draft')) {
                $body = json_decode((string) json_encode($request->getParsedBody()), true);
                $sopId = is_string($body['sop_id'] ?? null) ? trim($body['sop_id']) : '';
                $focus = is_string($body['focus'] ?? null) ? trim($body['focus']) : null;
                if ($sopId === '') {
                    throw new InvalidArgumentException('Sélectionnez une procédure (SOP) source pour générer le brouillon.');
                }

                return $this->json(['data' => $this->roleplays->draftFromSop($workspace, $user, $sopId, $focus)]);
            }

            $lessonId = (string) $request->getAttribute('lid');
            $lesson = $this->courses->find(LessonEntity::class, $lessonId, $workspace);
            if (
                $lesson === null
                || !$lesson->getSection()->getCourse()->getId()->equals($course->getId())
                || $lesson->getType() !== LessonEntity::ROLEPLAY
            ) {
                throw new NotFoundException(param: 'lid');
            }

            if ($method === RequestMethod::GET->value) {
                return $this->json(['data' => $this->roleplays->view($lesson)]);
            }

            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $payload = is_array($body) ? $body : [];
            $this->roleplays->write($lesson, $payload);
            $this->em->flush();

            return $this->json(['data' => $this->roleplays->view($lesson)]);
        } catch (FeatureNotIncludedException $e) {
            return $this->json(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_roleplay',
            );
        }
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function json(array $payload, StatusCode $status = StatusCode::OK): ResponseInterface
    {
        return (new JsonResponse($payload, $status))
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
