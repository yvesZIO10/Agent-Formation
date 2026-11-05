<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\AgentRunEntity;
use Agent\Domain\Entities\TrainingRequestEntity;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * What the agent did for one request, run by run, read back from the signed
 * ledger. The ledger only holds pseudonyms: they are computed again here, and
 * the company of the row must be this one.
 */
#[Route(path: '/[uuid:id]/training-requests/[uuid:rid]/journal', method: RequestMethod::GET)]
class TrainingRequestJournalRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(Permission::TRAINING_REQUEST, $user, $request->getAttribute('id'));

        $training = $this->em->find(TrainingRequestEntity::class, new Id($request->getAttribute('rid')));
        if (!$training instanceof TrainingRequestEntity || !$training->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'rid');
        }

        $companies = array_values($this->audit->pseudonyms('workspace', 'workspace', (string) $workspace->getId()));
        $runs = $this->em->getRepository(AgentRunEntity::class)->findBy(['trainingRequest' => $training], ['startedAt' => 'ASC']);

        $data = [];
        foreach ($runs as $run) {
            $rows = $this->em->getConnection()->fetchAllAssociative(
                "SELECT occurred_at, metadata FROM security_audit_log WHERE event_type = 'agent.step'"
                . ' AND subject_ref IN (:runs) AND workspace_ref IN (:companies) ORDER BY sequence_id',
                [
                    'runs' => array_values($this->audit->pseudonyms('subject', 'agent_run', (string) $run->getId())),
                    'companies' => $companies,
                ],
                ['runs' => ArrayParameterType::STRING, 'companies' => ArrayParameterType::STRING],
            );

            $data[] = [
                'id' => $run->getId(),
                'kind' => $run->getKind(),
                'status' => $run->getStatus(),
                'duration_seconds' => $run->getDurationSeconds(),
                'events' => array_map(
                    fn (array $row) => ['at' => $row['occurred_at']] + json_decode((string) $row['metadata'], true),
                    $rows,
                ),
            ];
        }

        return new JsonResponse(['data' => $data]);
    }
}
