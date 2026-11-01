<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Microsoft\Application\Graph\GraphSecurityContext;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Repositories\MicrosoftWorkspaceIdentityRepositoryInterface;
use Microsoft\Domain\ValueObjects\GraphAccessMode;
use Presentation\Exceptions\NotFoundException;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;

final class SharePointWriteApiSupport
{
    public function __construct(private MicrosoftWorkspaceIdentityRepositoryInterface $identities)
    {
    }
    public function delegatedContext(Id $workspaceId, SharePointBindingEntity $binding, UserEntity $actor): GraphSecurityContext
    {
        try { return (new \Microsoft\Application\Graph\DelegatedWriteContextFactory($this->identities))->create($workspaceId, $binding, $actor); }
        catch (\DomainException $error) { throw new NotFoundException(previous: $error); }
    }
}
