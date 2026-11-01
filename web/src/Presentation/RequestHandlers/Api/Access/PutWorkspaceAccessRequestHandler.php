<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/workspace', method: RequestMethod::PUT)]
final class PutWorkspaceAccessRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private AccessGrantManager $manager,
        private ResourceAccessGrantRepositoryInterface $grants,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$user, $resource, $type] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::SHARE,
        );
        if (\Ai\Domain\Services\LibraryItemReadPolicy::keptByAuthor($resource)) {
            throw new ValidationException(__('This conversation holds passages from internal documents checked against your own access: it cannot be shared.'), 'role');
        }
        try {
            $grant = $this->manager->setWorkspaceGrant(
                $user,
                $resource,
                $this->roleFromRequest($request, true),
                type: $type,
            );
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'Workspace access cannot be updated for this resource.',
                'role',
                previous: $exception,
            );
        }
        $this->grants->flush();

        return new JsonResponse([
            'object' => 'resource_access_grant',
            'principal_type' => 'workspace',
            'role' => $grant->getRole()->value,
        ]);
    }
}
