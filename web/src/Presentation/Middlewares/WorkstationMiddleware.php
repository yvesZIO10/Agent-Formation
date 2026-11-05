<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use Agent\Application\WorkstationAudit;
use Agent\Domain\Entities\WorkstationEntity;
use Doctrine\ORM\EntityManagerInterface;
use Presentation\Exceptions\UnauthorizedException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\Tenancy\WorkspaceScope;

/**
 * The only door of a workstation token: it opens the agent API, into the
 * workspace of the workstation, and only there. The status is read on every
 * request, so a revocation applies to the next one.
 */
final class WorkstationMiddleware implements MiddlewareInterface
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceScope $scope,
        private WorkstationAudit $audit,
    ) {
    }

    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $header = $request->getHeaderLine('Authorization');
        if (preg_match('/\ABearer[ \t]+([0-9a-f]{64})\z/D', $header, $matches) !== 1) {
            throw new UnauthorizedException();
        }

        $hash = WorkstationEntity::hashToken($matches[1]);
        $workstation = $this->scope->global(
            fn(): ?WorkstationEntity => $this->em
                ->getRepository(WorkstationEntity::class)
                ->findOneBy(['tokenHash' => $hash]),
        );

        if ($workstation === null) {
            throw new UnauthorizedException();
        }

        if (!$workstation->isActive()) {
            $this->audit->record($workstation, 'agent.token.refused', 'workstation', (string) $workstation->getId(), 'denied');

            throw new UnauthorizedException();
        }

        $this->scope->enterAsWorkstation($workstation->getWorkspace());
        $workstation->markSeen();

        return $handler->handle($request->withAttribute(WorkstationEntity::class, $workstation));
    }
}
