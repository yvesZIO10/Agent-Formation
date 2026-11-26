<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use InvalidArgumentException;
use Laminas\Diactoros\Stream;
use Learning\Application\Courses;
use Learning\Application\ScormExporter;
use Learning\Domain\Entities\CourseEntity;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * Exports a published (or archived) course as a self-contained ADL SCORM 1.2 `.zip` package (Lot 9, PR 2).
 * Restricted to creators, admins and owners of the company; learners and other companies are refused.
 */
#[Route(path: '/[uuid:id]/courses/[uuid:kid]/export/scorm', method: RequestMethod::GET)]
class CourseScormExportRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Courses $courses,
        private ScormExporter $exporter,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        $course = $this->courses->find(CourseEntity::class, $request->getAttribute('kid'), $workspace)
            ?? throw new NotFoundException(param: 'kid');

        $query = $request->getQueryParams();
        $mode = is_string($query['media'] ?? null) ? trim($query['media']) : ScormExporter::MODE_EMBEDDED;

        try {
            $bundle = $this->exporter->export($course, $mode);
        } catch (InvalidArgumentException $invalid) {
            throw new HttpException(
                message: $invalid->getMessage(),
                statusCode: StatusCode::UNPROCESSABLE_ENTITY,
                errorCode: 'invalid_scorm_export',
            );
        }

        $this->audit->recordBestEffort(
            'learning.course.scorm_exported',
            'success',
            'user',
            (string) $user->getId(),
            'course',
            (string) $course->getId(),
            (string) $workspace->getId(),
            [
                'mode' => $bundle['mode'],
                'lessons_count' => $bundle['lessons_count'],
                'bytes' => strlen($bundle['zip']),
            ],
        );

        $stream = new Stream('php://temp', 'wb+');
        $stream->write($bundle['zip']);
        $stream->rewind();

        return new Response($stream, StatusCode::OK, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $bundle['filename'] . '"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Scorm-Version' => '1.2',
            'X-Scorm-Media-Mode' => $bundle['mode'],
        ]);
    }
}
