<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Services\MeetingReportService;
use Ai\Application\Services\MeetingReportWriter;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The meeting's shared report (29/10): GET reads it, POST writes it once,
 * or again with `rewrite`.
 * Whoever sees the meeting sees the report; writing it needs the right to
 * edit the meeting, as it is paid once for everyone.
 */
#[Route(path: '/[uuid:id]/report', method: RequestMethod::GET)]
#[Route(path: '/[uuid:id]/report', method: RequestMethod::POST)]
class MeetingReportRequestHandler extends LibraryApi implements RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $accessControl,
        private MeetingReportService $reports,
        private MeetingReportWriter $writer,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $write = $request->getMethod() === RequestMethod::POST->value;

        $meeting = $this->reports->meeting((string) $request->getAttribute('id'), $workspace);
        if ($meeting === null) {
            throw new NotFoundException(param: 'id');
        }

        $this->accessControl->denyUnlessGranted(
            $write ? Permission::LIBRARY_ITEM_EDIT : Permission::LIBRARY_ITEM_READ,
            $user,
            $meeting
        );

        $report = $this->reports->find($meeting);
        if ($write) {
            // Paid once and longer than the web server waits: it ends even if the page stops listening.
            ignore_user_abort(true);
            $again = !empty(((object) $request->getParsedBody())->rewrite);
            $report = $this->writer->ensure($report, $meeting, $workspace, $again);
        }

        if ($report === null) {
            throw new NotFoundException(param: 'id');
        }

        return new JsonResponse([
            'object' => 'meeting_report',
            'id' => $report->getId(),
            'markdown' => $this->reports->markdown($report),
            'cost' => $report->getCost(),
            'actions' => $report->getMeta(MeetingReportService::ACTIONS),
            'actions_heading' => $report->getMeta(MeetingReportService::ACTIONS_HEADING),
            // The meeting's meta as it is now, with the first names heard.
            'meta' => $meeting->getMeta(),
        ]);
    }
}
