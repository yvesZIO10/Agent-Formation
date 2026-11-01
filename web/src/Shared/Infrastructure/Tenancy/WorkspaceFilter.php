<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Tenancy;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;
use Override;
use Shared\Domain\WorkspaceScoped;
use Workspace\Domain\Entities\WorkspaceMembershipEntity;

/**
 * Isolation of the workspaces, in the SQL of every entity read. Fails closed:
 * without a current workspace, a scoped entity reads as nothing.
 *
 * Only {@see WorkspaceScope} sets its parameters. The values are hexadecimal
 * and go through UNHEX: raw UUID bytes are not valid utf8mb4 literals.
 */
final class WorkspaceFilter extends SQLFilter
{
    public const NAME = 'workspace';

    #[Override]
    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        if (!$targetEntity->getReflectionClass()->implementsInterface(WorkspaceScoped::class)) {
            return '';
        }

        $conditions = [];
        if ($this->hasParameter('workspace')) {
            $conditions[] = sprintf('%s.workspace_id = UNHEX(%s)', $targetTableAlias, $this->getParameter('workspace'));
        }

        // A person sees their own memberships everywhere: it is how the
        // current workspace is resolved and how their workspaces are listed.
        if ($targetEntity->getName() === WorkspaceMembershipEntity::class && $this->hasParameter('user')) {
            $conditions[] = sprintf('%s.user_id = UNHEX(%s)', $targetTableAlias, $this->getParameter('user'));
        }

        return $conditions === [] ? '1 = 0' : '(' . implode(' OR ', $conditions) . ')';
    }
}
