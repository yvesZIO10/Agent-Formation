<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Application\Graph\GraphCapability;
use Microsoft\Domain\Entities\MicrosoftCapabilityControlEntity;
use Microsoft\Domain\Repositories\MicrosoftCapabilityControlRepositoryInterface;
use Microsoft\Domain\Repositories\MicrosoftTenantConnectionRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use User\Domain\Entities\UserEntity;

#[Route(path: '/connections/[uuid:connection_id]/capabilities/[*:capability]', method: RequestMethod::PUT)]
final class SetMicrosoftCapabilityRequestHandler extends MicrosoftWorkspaceApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkspaceKnowledgeAccessControl $access, private MicrosoftTenantConnectionRepositoryInterface $connections, private MicrosoftCapabilityControlRepositoryInterface $controls, private EntityManagerInterface $em, private ?SecurityAuditTrail $audit = null)
    {
    }
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['enabled' => 'required|bool']);
        /** @var UserEntity $actor */ $actor = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $actor, (string) $request->getAttribute('workspace_id'));
        $connection = $this->connections->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('connection_id')));
        $capability = GraphCapability::tryFrom((string) $request->getAttribute('capability'));
        if ($connection === null || $capability === null) {
            throw new NotFoundException();
        }
        /** @var object{enabled:bool} $body */ $body = $request->getParsedBody();
        $applicable = $this->controls->applicable($workspace->getId(), $connection->getTenantId(), $connection->getId(), $capability);
        $control = $applicable[0] ?? new MicrosoftCapabilityControlEntity($workspace, $connection->getTenantId(), $capability, $body->enabled, $connection);
        $control->setEnabled($body->enabled);
        $this->controls->add($control);
        $this->em->flush();
        $this->audit?->recordBestEffort('microsoft.capability_changed', 'success', 'user', (string) $actor->getId(), 'microsoft_capability', (string) $control->getId(), (string) $workspace->getId(), ['capability' => $capability->value, 'enabled' => $body->enabled]);
        return new JsonResponse(['capability' => $capability->value, 'enabled' => $control->isEnabled()], headers: ['Cache-Control' => 'no-store']);
    }
}
