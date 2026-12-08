<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Billing\Domain\Exceptions\FeatureNotIncludedException;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\Catalogue;
use Learning\Application\Courses;
use Learning\Application\LessonLocked;
use Learning\Application\Simulations;
use Learning\Domain\Entities\CourseEntity;
use Learning\Domain\Entities\LessonEntity;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\WorkspaceMembershipRole;

/**
 * Lot 13, PR 13.2: Workspace-scoped proxy streaming a DemoBox Mirror N1 step's
 * before-action JPEG capture to an authorized learner or creator (never exposes raw S3 keys).
 */
#[Route(path: '/[uuid:id]/catalogue/[uuid:kid]/lessons/[uuid:lid]/simulation-frame/[i:step]', method: RequestMethod::GET)]
class CatalogueSimulationFrameRequestHandler extends WorkspaceApi implements RequestHandlerInterface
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
        $course = $this->catalogue->find($request->getAttribute('kid'), $workspace, $user);
        $previewDraft = false;
        if ($course === null) {
            $role = $this->ac->roleOf($user, $workspace);
            if ($role !== null && $role !== WorkspaceMembershipRole::LEARNER) {
                $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace);
                $previewDraft = $course !== null;
            }
        }
        if ($course === null) {
            throw new NotFoundException(param: 'kid');
        }

        if ($previewDraft) {
            $lesson = null;
            $lid = (string) $request->getAttribute('lid');
            foreach ($this->courses->lessons($course) as $candidate) {
                if ((string) $candidate->getId() === $lid) {
                    $lesson = $candidate;
                    break;
                }
            }
        } else {
            try {
                $lesson = $this->catalogue->lesson($course, (string) $request->getAttribute('lid'), $user);
            } catch (LessonLocked $locked) {
                throw new HttpException(
                    message: $locked->getMessage(),
                    statusCode: StatusCode::FORBIDDEN,
                    errorCode: $locked->scope === LessonLocked::COURSE ? 'course_locked' : 'lesson_locked',
                    previous: $locked,
                );
            }
        }

        if ($lesson === null || $lesson->getType() !== LessonEntity::SIMULATION) {
            throw new NotFoundException(param: 'lid');
        }

        $stepIndex = (int) $request->getAttribute('step');
        try {
            $frame = $this->simulations->streamFrame($lesson, $stepIndex);
        } catch (FeatureNotIncludedException $e) {
            throw new HttpException(
                message: $e->getMessage(),
                statusCode: StatusCode::FORBIDDEN,
                errorCode: 'feature_not_included',
                previous: $e,
            );
        }
        if ($frame === null) {
            throw new NotFoundException(param: 'step');
        }

        return (new Response(
            status: StatusCode::OK,
            headers: [
                'Content-Type' => 'image/jpeg',
                'Content-Length' => (string) $frame['length'],
                'Cache-Control' => 'private, max-age=300',
            ],
        ))->withBody($frame['body']);
    }
}
