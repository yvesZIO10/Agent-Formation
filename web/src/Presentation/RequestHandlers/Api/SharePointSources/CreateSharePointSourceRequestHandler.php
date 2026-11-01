<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Microsoft\Domain\Entities\SharePointSourceScopeEntity;
use Microsoft\Domain\Repositories\SharePointBindingRepositoryInterface;
use Microsoft\Domain\Repositories\SharePointSourceScopeRepositoryInterface;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkspaceKnowledgeAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\Validator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

#[Route(path: '', method: RequestMethod::POST)]
final class CreateSharePointSourceRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkspaceKnowledgeAccessControl $access, private SharePointBindingRepositoryInterface $bindings, private SharePointSourceScopeRepositoryInterface $sources, private EntityManagerInterface $em) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['binding_id' => 'required|uuid', 'name' => 'required|string|max:255']);
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string) $request->getAttribute('workspace_id'));
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new NotFoundException(); }
        /** @var object{binding_id:string,name:string} $body */ $body = $request->getParsedBody();
        $binding = $this->bindings->findForWorkspaceAndId($workspace->getId(), new Id($body->binding_id));
        if ($binding === null) { throw new NotFoundException(); }
        $existing = $this->sources->findForBinding($workspace->getId(), $binding);
        if ($existing !== null) {
            return new JsonResponse(['id' => (string) $existing->getId(), 'state' => $existing->getState()->value], headers: ['Cache-Control' => 'no-store']);
        }
        $source = new SharePointSourceScopeEntity($binding, $body->name);
        $this->sources->add($source);
        $this->em->flush();
        return new JsonResponse(['id' => (string) $source->getId(), 'state' => $source->getState()->value], headers: ['Cache-Control' => 'no-store']);
    }
}
