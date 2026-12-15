<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Workspaces;

use Billing\Application\Services\Credits;
use Billing\Application\Services\QuotaService;
use Billing\Domain\ValueObjects\Quota;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Admin\Api\WorkspaceResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

/** One company for the screen of the administration, with credits, consumption, quotas, roles, and activity. */
#[Route(path: '/[uuid:id]', method: RequestMethod::GET)]
class ReadWorkspaceRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private Credits $credits,
        private QuotaService $quotas,
        private Connection $db,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            /** @var WorkspaceEntity $ws */
            $ws = $this->dispatcher->dispatch(new ReadWorkspaceCommand($request->getAttribute('id')));
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $entitled = $ws->getEntitledSubscription();
        $usage = $this->quotas->usage($ws);
        $wsBytes = $ws->getId()->getValue()->getBytes();

        $memberRoles = [];
        $owner = $ws->getOwner();
        $memberRoles[(string) $owner->getId()->getValue()] = 'owner';
        foreach ($ws->getUsers() as $member) {
            $uid = (string) $member->getId()->getValue();
            $memberRoles[$uid] = $ws->roleOf($member)?->value ?? 'learner';
        }

        $courseStats = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS total, SUM(CASE WHEN status = \'published\' THEN 1 ELSE 0 END) AS published FROM course WHERE workspace_id = ?',
            [$wsBytes],
            [ParameterType::BINARY],
        ) ?: ['total' => 0, 'published' => 0];

        $webinarStats = $this->db->fetchAssociative(
            'SELECT COUNT(*) AS total, SUM(CASE WHEN status = \'live\' THEN 1 ELSE 0 END) AS live_count FROM webinar WHERE workspace_id = ?',
            [$wsBytes],
            [ParameterType::BINARY],
        ) ?: ['total' => 0, 'live_count' => 0];

        $knowledgeCount = (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM knowledge_file WHERE workspace_id = ?',
            [$wsBytes],
            [ParameterType::BINARY],
        );

        $base = (new WorkspaceResource($ws, ['user', 'subscription.order']))->jsonSerialize();

        return new JsonResponse([
            ...$base,
            'credits' => $this->credits->adminSummary($ws),
            'quotas' => [
                'members' => [
                    'used' => $usage['members'],
                    'cap' => $entitled ? Quota::MEMBERS->capOf($entitled) : 0,
                ],
                'storage_bytes' => [
                    'used' => $usage['storage_bytes'],
                    'cap' => $entitled ? Quota::STORAGE_BYTES->capOf($entitled) : 0,
                ],
                'seats' => [
                    'by_seat' => $entitled?->isBoughtBySeat() ?? false,
                    'creator_bought' => $entitled?->seatsOf(true),
                    'creator_taken' => $ws->seatsTaken(true),
                    'learner_bought' => $entitled?->seatsOf(false),
                    'learner_taken' => $ws->seatsTaken(false),
                ],
            ],
            'member_roles' => $memberRoles,
            'activity_counts' => [
                'courses_total' => (int) ($courseStats['total'] ?? 0),
                'courses_published' => (int) ($courseStats['published'] ?? 0),
                'webinars_total' => (int) ($webinarStats['total'] ?? 0),
                'webinars_live' => (int) ($webinarStats['live_count'] ?? 0),
                'knowledge_files' => $knowledgeCount,
            ],
        ], headers: ['Cache-Control' => 'no-store, private']);
    }
}
