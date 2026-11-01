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
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Repositories\UserRepositoryInterface;

#[Route(path: '/[:resource_type]/[uuid:resource_id]/members/[uuid:user_id]', method: RequestMethod::PUT)]
final class PutMemberAccessRequestHandler extends AccessApi implements RequestHandlerInterface
{
    public function __construct(
        private AccessResourceResolver $resolver,
        private AccessResourceDescriptorFactory $descriptors,
        private AccessDecisionService $access,
        private AccessGrantManager $manager,
        private ResourceAccessGrantRepositoryInterface $grants,
        private UserRepositoryInterface $users,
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
            $member = $this->users->ofId(new Id((string) $request->getAttribute('user_id')));
        } catch (\Throwable $exception) {
            throw new NotFoundException(previous: $exception);
        }
        try {
            $grant = $this->manager->setUserGrant(
                $user,
                $resource,
                $member,
                $this->roleFromRequest($request),
                type: $type,
            );
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'Member access cannot be updated for this resource.',
                'role',
                previous: $exception,
            );
        }
        $this->grants->flush();

        return new JsonResponse([
            'object' => 'resource_access_grant',
            'principal_type' => 'user',
            'principal_id' => (string) $member->getId(),
            'role' => $grant->getRole()->value,
        ]);
    }
}
