<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Doctrine\ORM\EntityManagerInterface;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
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

#[Route(path: '/[uuid:source_id]', method: RequestMethod::PATCH)]
final class UpdateSharePointSourceRequestHandler extends SharePointSourcesApi implements RequestHandlerInterface
{
    public function __construct(private Validator $validator, private WorkspaceKnowledgeAccessControl $access, private SharePointSourceScopeRepositoryInterface $sources, private EntityManagerInterface $em) {}
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->validator->validateRequest($request, ['name' => 'nullable|string|max:255', 'action' => 'nullable|string|in:suspend,resume']);
        /** @var UserEntity $user */ $user = $request->getAttribute(UserEntity::class);
        $workspace = $this->access->getGrantedWorkspace(Permission::WORKSPACE_OWNER, $user, (string) $request->getAttribute('workspace_id'));
        if (!$workspace->getOwner()->getId()->equals($user->getId())) { throw new NotFoundException(); }
        $source = $this->sources->findForWorkspaceAndId($workspace->getId(), new Id((string) $request->getAttribute('source_id')));
        if ($source === null) { throw new NotFoundException(); }
        $body = (array) $request->getParsedBody();
        if (is_string($body['name'] ?? null) && trim($body['name']) !== '') { $source->rename($body['name']); }
        if (($body['action'] ?? null) === 'suspend') { $source->suspend(); }
        if (($body['action'] ?? null) === 'resume') { $source->resume(); }
        $this->em->flush();
        return new JsonResponse(['id' => (string) $source->getId(), 'state' => $source->getState()->value], headers: ['Cache-Control' => 'no-store']);
    }
}
