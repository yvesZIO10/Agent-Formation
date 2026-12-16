<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Workspaces;

use Agent\Domain\Entities\PairingCodeEntity;
use Agent\Domain\Entities\WorkstationEntity;
use Agent\Domain\ValueObjects\WorkstationStatus;
use Billing\Application\Services\PlanEntitlements;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceAccessControl;
use Presentation\Resources\DateTimeResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * A code for one's own machine: the screen shows it here, and never again.
 * Whoever makes tutorials pairs their PC, which then takes only their requests.
 */
#[Route(path: '/[uuid:id]/workstations/pairing-codes', method: RequestMethod::POST)]
class PairingCodesRequestHandler extends WorkspaceApi implements
    RequestHandlerInterface
{
    public function __construct(
        private WorkspaceAccessControl $ac,
        private Validator $validator,
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
        private ?PlanEntitlements $entitlements = null,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        $workspace = $this->ac->getGrantedWorkspace(
            Permission::TRAINING_REQUEST,
            $user,
            $request->getAttribute('id')
        );
        $this->entitlements?->assertEnabled($workspace, PlanEntitlements::FEATURE_WORKSTATIONS);
        $activeCount = (int) $this->em->getRepository(WorkstationEntity::class)->count([
            'workspace' => $workspace,
            'status' => WorkstationStatus::ACTIVE,
        ]);
        $this->entitlements?->assertWithinQuota(
            $workspace,
            PlanEntitlements::QUOTA_WORKSTATIONS_CAP,
            $activeCount,
            'postes Windows actifs',
        );

        $this->validator->validateRequest($request, [
            'name' => 'required|string|max:50',
        ]);

        /** @var object{name:string} */
        $payload = $request->getParsedBody();

        $pairing = new PairingCodeEntity($workspace, new Name($payload->name), $user);
        $this->em->persist($pairing);

        $this->audit->recordBestEffort(
            'agent.pairing.code_created',
            'success',
            'user',
            (string) $user->getId(),
            'pairing_code',
            (string) $pairing->getId(),
            (string) $workspace->getId(),
        );

        return new JsonResponse(
            [
                'code' => $pairing->getCode(),
                'name' => $pairing->getName(),
                'expires_at' => new DateTimeResource($pairing->getExpiresAt()),
            ],
            StatusCode::CREATED,
            ['Cache-Control' => 'no-store'],
        );
    }
}
