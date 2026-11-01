<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\ResourcePublisherRegistry;
use Access\Domain\Repositories\ResourceAccessGrantRepositoryInterface;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\AccessResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use User\Domain\Repositories\UserRepositoryInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]', method: RequestMethod::GET)]
final class ReadResourceAccessRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private ResourceAccessGrantRepositoryInterface $grants,
        private UserRepositoryInterface $users,
        private ResourcePublisherRegistry $publishers,
        #[Inject('option.features.community.is_enabled')]
        private bool $communityEnabled = false,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [, , , $descriptor, $decision] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
        );

        return new JsonResponse(new AccessResource(
            $descriptor,
            $decision,
            $this->grants,
            $this->users,
            $this->publishers,
            communityEnabled: $this->communityEnabled,
        ));
    }
}
