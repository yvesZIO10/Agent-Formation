<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Application\Services\ResourceOwnershipService;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Repositories\UserRepositoryInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/transfer', method: RequestMethod::POST)]
final class TransferResourceAccessRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private ResourceOwnershipService $ownership,
        private UserRepositoryInterface $users,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        [$actor, $resource] = $this->accessContext(
            $request,
            $this->resolver,
            $this->descriptors,
            $this->access,
            AccessCapability::TRANSFER,
        );
        $payload = (array) $request->getParsedBody();
        if (!is_string($payload['user_id'] ?? null)) {
            throw new ValidationException('A new owner is required.', 'user_id');
        }
        try {
            $newOwner = $this->users->ofId(new Id($payload['user_id']));
        } catch (\Throwable $exception) {
            throw new NotFoundException(previous: $exception);
        }
        try {
            $this->ownership->transfer($actor, $resource, $newOwner);
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'This resource cannot be transferred to the selected user.',
                'user_id',
                previous: $exception,
            );
        }

        return new JsonResponse([
            'object' => 'resource_ownership',
            'owner' => new \Presentation\Resources\Api\UserResource($newOwner),
        ]);
    }
}
