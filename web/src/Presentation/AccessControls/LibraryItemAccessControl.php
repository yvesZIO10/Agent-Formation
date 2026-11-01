<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\Services\LibraryItemReadPolicy;
use Ai\Domain\ValueObjects\Visibility;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

class LibraryItemAccessControl
{
    public const DELETE = 'delete';

    public function __construct(
        private Dispatcher $dispatcher,
        private ?LibraryItemReadPolicy $readPolicy = null,
        private ?AccessDecisionService $access = null,
        #[Inject('option.features.community.is_enabled')]
        private bool $communityEnabled = false,
        private PrivateModeContext $privateMode = new PrivateModeContext(),
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|AbstractLibraryItemEntity $item
    ): bool {
        if (is_string($item)) {
            $item = $this->getItem($item);
        }

        // A temporary item exists only for the private-mode session that made
        // it, whatever the permission and whoever asks -- the owner included.
        if (!$this->isInSession($item)) {
            return false;
        }

        $capability = match ($permission) {
            Permission::LIBRARY_ITEM_READ => AccessCapability::READ,
            Permission::LIBRARY_ITEM_COMMENT => AccessCapability::COMMENT,
            Permission::LIBRARY_ITEM_EDIT => AccessCapability::EDIT,
            Permission::LIBRARY_ITEM_DELETE => AccessCapability::TRASH,
            default => null,
        };

        // A conversation holding workspace knowledge stays with its author, whatever its sharing says.
        if (($author = LibraryItemReadPolicy::authorOnly($user, $item)) !== null) {
            return $author;
        }

        if ($user->getRole() === Role::ADMIN) {
            if ($capability !== null && $this->access !== null) {
                $this->access->isGranted($capability, $user, $item);
            }
            return true;
        }
        if ($item->hasMeta('agent_privacy_review')) { return false; }

        if ($this->access !== null && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            // The community feed lists what owners published, across
            // workspaces. AccessDecisionService leaves PUBLIC items to their
            // own routes, so reading a listed item is granted here: read only,
            // only while it is listed, and only while the feed exists.
            if (
                $permission === Permission::LIBRARY_ITEM_READ
                && $this->isListedInCommunity($item)
            ) {
                return true;
            }

            return $capability !== null
                && !$item->hasMeta('coach_runtime')
                && $this->access->isGranted($capability, $user, $item);
        }

        $isGranted = match ($permission) {
            Permission::LIBRARY_ITEM_DELETE => $this->canDelete($user, $item),
            Permission::LIBRARY_ITEM_COMMENT => $this->canEdit($user, $item),
            Permission::LIBRARY_ITEM_EDIT => $this->canEdit($user, $item),
            Permission::LIBRARY_ITEM_READ => $this->canRead($user, $item),
            default =>  false
        };

        if ($capability !== null) {
            $this->access?->compareLegacyDecision($isGranted, $capability, $user, $item);
        }

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|AbstractLibraryItemEntity $item
    ): void {
        if (is_string($item)) {
            $item = $this->getItem($item);
        }

        // Not found rather than forbidden: outside its session a temporary
        // item should not be told apart from one that does not exist.
        if (!$this->isInSession($item)) {
            throw new NotFoundException();
        }

        if (!$this->isGranted($permission, $user, $item)) {
            // Do not disclose the existence of another tenant's resources.
            if (
                $permission === Permission::LIBRARY_ITEM_READ
                || !$this->isCurrentWorkspace($user, $item)
                || !$this->isGranted(Permission::LIBRARY_ITEM_READ, $user, $item)
            ) {
                throw new NotFoundException();
            }

            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function isListedInCommunity(AbstractLibraryItemEntity $item): bool
    {
        return $this->communityEnabled
            && $item->isSharedToCommunity()
            && $item->getVisibility() === Visibility::PUBLIC
            && !$item->isTrashed()
            && !$item->hasMeta('coach_runtime');
    }

    private function isInSession(AbstractLibraryItemEntity $item): bool
    {
        return $item->isAccessibleIn($this->privateMode->getSession());
    }

    private function canRead(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return ($this->readPolicy ??= new LibraryItemReadPolicy())
            ->isGranted($user, $item);
    }

    private function canEdit(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        if (
            $item->hasMeta('coach_runtime')
            || !$this->isCurrentWorkspace($user, $item)
        ) {
            return false;
        }

        if ($this->isOwner($user, $item)) {
            return true;
        }

        return $item->getVisibility() === Visibility::WORKSPACE
            && $this->isWorkspaceMember($user, $item);
    }

    private function canDelete(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        if (
            $item->hasMeta('coach_runtime')
            || !$this->isCurrentWorkspace($user, $item)
        ) {
            return false;
        }

        return $this->isOwner($user, $item)
            || $this->isWorkspaceOwner($user, $item);
    }

    private function isOwner(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return $item->getUser()->getId()->getValue()->toString()
            === $user->getId()->getValue()->toString();
    }

    private function isWorkspaceOwner(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return $item->getWorkspace()->getOwner()->getId()->getValue()->toString()
            === $user->getId()->getValue()->toString();
    }

    private function isWorkspaceMember(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        if ($this->isWorkspaceOwner($user, $item)) {
            return true;
        }

        foreach ($item->getWorkspace()->getUsers() as $member) {
            if (
                $member->getId()->getValue()->toString()
                === $user->getId()->getValue()->toString()
            ) {
                return true;
            }
        }

        return false;
    }

    private function isCurrentWorkspace(
        UserEntity $user,
        AbstractLibraryItemEntity $item
    ): bool {
        return $item->getWorkspace()->getId()->equals(
            $user->getCurrentWorkspace()->getId()
        );
    }

    private function getItem(string $id): AbstractLibraryItemEntity
    {
        try {
            $cmd = new ReadLibraryItemCommand($id);

            /** @var AbstractLibraryItemEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException) {
            // Missing and unauthorized resources deliberately share the same
            // response shape and message.
            throw new NotFoundException();
        }

        return $item;
    }
}
