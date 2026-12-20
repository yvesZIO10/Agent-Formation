<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Workspaces;

use Billing\Application\Services\Credits;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Application\Commands\ReadWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;

/**
 * Super-admin support action: grants a manual credit adjustment (commercial gesture / credit note)
 * to a workspace, recorded in both the credit ledger and the signed HMAC audit trail.
 */
#[Route(path: '/[uuid:id]/credits', method: RequestMethod::POST)]
class AdjustWorkspaceCreditsRequestHandler extends WorkspaceApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private Credits $credits,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $admin */
        $admin = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute('id');

        try {
            /** @var WorkspaceEntity $workspace */
            $workspace = $this->dispatcher->dispatch(new ReadWorkspaceCommand($id));
        } catch (WorkspaceNotFoundException $th) {
            throw new NotFoundException(param: 'id', previous: $th);
        }

        $body = json_decode((string) json_encode($request->getParsedBody()), true) ?: [];
        $amount = (float) ($body['amount'] ?? 0);
        $reason = trim((string) ($body['reason'] ?? ''));

        if ($amount <= 0 || $amount > 10_000_000) {
            throw new HttpException('Le montant de crédits doit être strictement positif.', StatusCode::UNPROCESSABLE_ENTITY);
        }
        if (mb_strlen($reason) < 3) {
            throw new HttpException('Un motif d’au moins 3 caractères est obligatoire.', StatusCode::UNPROCESSABLE_ENTITY);
        }

        $operation = $body['operation_id'] ?? null;
        if (mb_strlen($reason) > 200 || ($operation !== null && (!is_string($operation) || !\Ramsey\Uuid\Uuid::isValid($operation)))) {
            throw new HttpException('Motif trop long ou identifiant invalide.', StatusCode::UNPROCESSABLE_ENTITY);
        }
        $applied = $this->credits->grant(
            $workspace,
            $amount,
            'admin_adjustment',
            mb_substr($reason, 0, 64),
            $admin,
            ($operation ?? \Ramsey\Uuid\Uuid::uuid4()->toString()) . '/' . $reason
        );
        if (!$applied) {
            return new JsonResponse(['data' => $this->credits->balance($workspace)]);
        }

        $this->audit->recordBestEffort(
            'admin.workspace.credits_adjusted',
            'success',
            'user',
            (string) $admin->getId()->getValue(),
            'workspace',
            (string) $workspace->getId()->getValue(),
            (string) $workspace->getId()->getValue(),
            ['amount' => (string) $amount, 'reason' => $reason, 'operation_id' => $operation],
        );

        return new JsonResponse(['data' => $this->credits->balance($workspace)]);
    }
}
