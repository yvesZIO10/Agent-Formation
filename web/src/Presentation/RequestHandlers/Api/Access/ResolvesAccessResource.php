<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Access\Domain\Services\AccessDecision;
use Access\Domain\Services\AccessDecisionService;
use Access\Domain\Services\AccessResourceDescriptor;
use Access\Domain\Services\AccessResourceDescriptorFactory;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessRole;
use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessResourceResolver;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role as PlatformRole;
use Workspace\Domain\Entities\WorkspaceEntity;

trait ResolvesAccessResource
{
    /** @return array{0:UserEntity,1:object,2:ResourceType,3:AccessResourceDescriptor,4:AccessDecision} */
    protected function accessContext(
        ServerRequestInterface $request,
        AccessResourceResolver $resolver,
        AccessResourceDescriptorFactory $descriptors,
        AccessDecisionService $access,
        AccessCapability $required = AccessCapability::READ,
    ): array {
        $user = $request->getAttribute(UserEntity::class);
        if (!$user instanceof UserEntity) {
            throw new HttpException(statusCode: StatusCode::UNAUTHORIZED);
        }

        $type = ResourceType::tryFrom(strtolower((string) $request->getAttribute('resource_type')));
        if ($type === null) {
            throw new ValidationException('Unsupported resource type.', 'resource_type');
        }

        try {
            $resource = $resolver->resolve($type, new Id((string) $request->getAttribute('resource_id')));
            $descriptor = $descriptors->describe($resource, $type);
        } catch (\Throwable $exception) {
            throw new NotFoundException(previous: $exception);
        }

        $requestWorkspace = $request->getAttribute(WorkspaceEntity::class);
        if (
            $user->getRole() !== PlatformRole::ADMIN
            && $descriptor->workspace !== null
            && (!$requestWorkspace instanceof WorkspaceEntity
                || !$requestWorkspace->getId()->equals($descriptor->workspace->getId()))
        ) {
            throw new NotFoundException();
        }

        $decision = $access->decide($user, $resource, $type, $required);
        if (!$decision->grants($required)) {
            if (!$decision->grants(AccessCapability::READ)) {
                throw new NotFoundException();
            }
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return [$user, $resource, $type->canonical(), $descriptor, $decision];
    }

    protected function roleFromRequest(ServerRequestInterface $request, bool $workspace = false): AccessRole
    {
        $payload = (array) $request->getParsedBody();
        $rawRole = trim((string) ($payload['role'] ?? ''));
        if ($workspace && $rawRole === '') {
            $rawRole = AccessRole::VIEWER->value;
        }
        $role = AccessRole::tryFrom(strtolower($rawRole));
        if ($role === null) {
            throw new ValidationException('Invalid access role.', 'role');
        }

        try {
            return $workspace ? $role->asWorkspaceGrant() : $role->asStoredGrant();
        } catch (\DomainException $exception) {
            throw new ValidationException(
                'This access role cannot be assigned.',
                'role',
                previous: $exception,
            );
        }
    }
}
