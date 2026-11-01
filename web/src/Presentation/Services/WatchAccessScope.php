<?php

declare(strict_types=1);

namespace Presentation\Services;

use Access\Domain\ValueObjects\ResourceType;
use Access\Infrastructure\AccessQueryScope;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

final class WatchAccessScope
{
    private bool $enforceAccess;

    public function __construct(
        private ?AccessQueryScope $accessScope = null,
        mixed $enforceAccess = null,
    ) {
        $this->enforceAccess = $enforceAccess !== null
            ? (bool) $enforceAccess
            // Same rule as AccessPolicyMode::current(): only an explicit « shadow » ignores sharing.
            : strtolower(trim((string) env('ACCESS_POLICY_MODE', 'enforce'))) !== 'shadow';
    }

    /** @return null|list<string> */
    public function folderIdBytes(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): ?array {
        if (!$this->enforceAccess) {
            return null;
        }

        $folderIds = $this->accessScope?->ids(
            ResourceType::WORK_FOLDER,
            $user,
            $workspace,
        ) ?? [];

        return array_map(
            static fn (Id $folderId): string => $folderId
                ->getValue()
                ->getBytes(),
            $folderIds,
        );
    }
}
