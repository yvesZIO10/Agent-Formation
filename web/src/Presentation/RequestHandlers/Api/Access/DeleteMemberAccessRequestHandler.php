<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\AccessGrantManager;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\PrincipalType;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\EmptyResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/members/[uuid:user_id]', method: RequestMethod::DELETE)]
final class DeleteMemberAccessRequestHandler extends AccessApi implements RequestHandlerInterface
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
        $this->manager->removeGrant(
            $user,
            $resource,
            PrincipalType::USER,
            (string) $request->getAttribute('user_id'),
            type: $type,
        );
        $this->grants->flush();

        return new EmptyResponse();
    }
}
