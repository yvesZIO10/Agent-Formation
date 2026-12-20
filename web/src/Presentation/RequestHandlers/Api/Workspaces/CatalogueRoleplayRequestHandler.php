<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Billing\Domain\Exceptions\InsufficientCreditsException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Learning\Application\Catalogue;
use Learning\Application\Courses;
use Learning\Application\LessonLocked;
use Learning\Application\RoleplayAttempts;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Shared\Domain\ProviderNames;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 17, PR 17.2: Learner live runtime API for AI Oral Roleplay (`LessonEntity::ROLEPLAY`):
 * - `GET  /[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay` (brief, limits, attempts)
 * - `POST /[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay/start` (open live voice session)
 * - `POST /[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay/attempts/[uuid:aid]/finish` (save transcript)
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay/start', method: RequestMethod::POST)]
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/roleplay/attempts/[uuid:aid]/finish', method: RequestMethod::POST)]
class CatalogueRoleplayRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Catalogue $catalogue,
        private Courses $courses,
        private RoleplayAttempts $attempts,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getLearningWorkspace($user, $request->getAttribute('id'), $request->getAttribute('kid'));
        $isGet = $request->getMethod() === RequestMethod::GET->value;
        $path = $request->getUri()->getPath();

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
        if ($lesson === null || $lesson->getType() !== LessonEntity::ROLEPLAY) {
            throw new NotFoundException(param: 'lid');
        }

        try {
            if ($isGet) {
                return $this->json(['data' => $this->attempts->viewForLearner($course, $lesson, $user)]);
            }

            $body = json_decode((string) json_encode($request->getParsedBody()), true);
            $payload = is_array($body) ? $body : [];

            if (str_ends_with($path, '/roleplay/start')) {
                $offerSdp = is_string($payload['sdp'] ?? null) ? $payload['sdp'] : null;

                return $this->json(
                    ['data' => $this->attempts->startAttempt($course, $lesson, $user, $offerSdp)],
                    StatusCode::CREATED,
                );
            }

            $attemptId = (string) $request->getAttribute('aid');
            $transcript = is_array($payload['transcript'] ?? null) ? array_values($payload['transcript']) : [];
            $duration = isset($payload['duration_seconds']) && is_numeric($payload['duration_seconds'])
                ? (int) $payload['duration_seconds']
                : 0;
            $voiceId = is_string($payload['voice_id'] ?? null) ? $payload['voice_id'] : null;
            $cancelled = !empty($payload['cancelled']);

            $result = $this->attempts->finishAttempt(
                $course,
                $lesson,
                $user,
                $attemptId,
                $transcript,
                $duration,
                $voiceId,
                $cancelled,
            );
            // Passing roleplay finishes the lesson & triggers Certificates / xAPI course completion.
            $this->catalogue->record($course, $lesson, $user, null, false);

            return $this->json([
                'data' => $result,
                'course' => $this->catalogue->view($course, $user),
            ]);
        } catch (FeatureNotIncludedException $e) {
            return $this->json(
                ['message' => ProviderNames::hide($e->getMessage()), 'code' => 'feature_not_included'],
                StatusCode::FORBIDDEN,
            );
        } catch (InsufficientCreditsException $e) {
            return $this->json(
                [
                    'message' => ProviderNames::hide($e->getMessage()),
                    'code' => $e->member ? 'member_credits_exhausted' : 'credits_exhausted',
                ],
                StatusCode::PAYMENT_REQUIRED,
            );
        } catch (InvalidArgumentException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_roleplay_session',
                previous: $e,
            );
        } catch (RuntimeException $e) {
            throw new HttpException(
                message: ProviderNames::hide($e->getMessage()),
                statusCode: StatusCode::SERVICE_UNAVAILABLE,
                errorCode: 'roleplay_voice_unavailable',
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
