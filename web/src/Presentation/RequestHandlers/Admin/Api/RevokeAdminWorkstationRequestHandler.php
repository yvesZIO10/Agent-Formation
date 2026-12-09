<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Agent\Domain\Entities\WorkstationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

/**
 * Super-admin emergency workstation revocation (`/admin/api/workstations/{id}/revoke`).
 */
#[Route(path: '/workstations/[uuid:id]/revoke', method: RequestMethod::POST)]
class RevokeAdminWorkstationRequestHandler extends AdminApi implements RequestHandlerInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private SecurityAuditTrail $audit,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity $admin */
        $admin = $request->getAttribute(UserEntity::class);
        $id = (string) $request->getAttribute('id');

        $ws = $this->em->find(WorkstationEntity::class, new Id($id));
        if (!$ws instanceof WorkstationEntity) {
            throw new NotFoundException(param: 'id');
        }

        $ws->revoke();
        $this->em->flush();

        $this->audit->recordBestEffort(
            'admin.workstation.revoked',
            'success',
            'user',
            (string) $admin->getId()->getValue(),
            'workstation',
            (string) $ws->getId()->getValue(),
            (string) $ws->getWorkspace()->getId()->getValue(),
            ['name' => mb_substr((string) $ws->getName()->value, 0, 120)],
        );

        return new JsonResponse(['data' => ['id' => $id, 'status' => 'revoked']]);
    }
}
