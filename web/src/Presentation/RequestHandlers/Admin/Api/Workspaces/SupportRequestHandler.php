<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Workspaces;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Learning\Application\Courses;
use Learning\Application\Reminders;
use Learning\Application\Tracking;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\AuditJournal;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\Tenancy\WorkspaceScope;
use Throwable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\TeamEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * The support (lot 6, palier 7, PR 6): the super-admin opens a company to read its courses, its teams and its
 * tracking, with a reason. Each opening is written to the signed ledger first, and nothing is shown if it cannot
 * be; the company reads it. Read only: there is no other route, and nothing here writes but the ledger.
 */
#[Route(path: '/[uuid:id]/support', method: RequestMethod::GET)]
class SupportRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public const REASONS = ['customer', 'incident', 'check'];

    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private Courses $courses,
        private Tracking $tracking,
        private Reminders $reminders,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $reason = $request->getQueryParams()['reason'] ?? null;
        if (!in_array($reason, self::REASONS, true)) {
            throw new HttpException(message: 'Choose why you open this company.', statusCode: StatusCode::UNPROCESSABLE_ENTITY, errorCode: 'invalid_reason');
        }
        $workspace = $this->em->find(WorkspaceEntity::class, new Id($request->getAttribute('id')));
        if (!$workspace instanceof WorkspaceEntity) {
            throw new NotFoundException(param: 'id');
        }
        /** @var UserEntity */
        $admin = $request->getAttribute(UserEntity::class);

        try {
            $this->audit->record(AuditJournal::SUPPORT_OPENED, 'success', 'admin', (string) $admin->getId(), 'workspace', (string) $workspace->getId(), (string) $workspace->getId(), ['reason' => $reason]);
        } catch (Throwable $unwritten) {
            throw new HttpException(message: 'The audit journal cannot be written: nothing was opened.', statusCode: StatusCode::SERVICE_UNAVAILABLE, errorCode: 'audit_unavailable', previous: $unwritten);
        }

        // As inside the company, as the cron reads it: its courses only, nobody's memberships.
        $data = $this->scope->within($workspace, fn(): array => [
            'courses' => $this->courses->all(),
            'teams' => array_map(static fn(TeamEntity $team): array => [
                'id' => (string) $team->getId(),
                'name' => $team->getName()->value,
                'members' => array_map(static fn(UserEntity $u): array => [
                    'id' => (string) $u->getId(),
                    'name' => trim($u->getFirstName()->value . ' ' . $u->getLastName()->value),
                ], iterator_to_array($team->getUsers(), false)),
                'leads' => $team->getLeadIds(),
            ], iterator_to_array($workspace->getTeams(), false)),
            'tracking' => $this->tracking->report($workspace, false) + [
                'reminders' => array_map(static fn(array $sent): array => ['email' => null] + $sent, $this->reminders->history($workspace)),
                'scope' => 'company',
            ],
        ]);

        return new JsonResponse(
            ['data' => ['company' => ['id' => (string) $workspace->getId(), 'name' => $workspace->getName()->value], 'reason' => $reason] + $data],
            headers: ['Cache-Control' => 'no-store'],
        );
    }
}
