<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Dataset\Application\Commands\ReadDataUnitCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;

class SourceAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ?AccessDecisionService $access = null,
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|AbstractDataUnitEntity $unit
    ): bool {
        if (is_string($unit)) {
            $unit = $this->getItem($unit);
        }

        $capability = match ($permission) {
            Permission::READ => AccessCapability::READ,
            Permission::EDIT => AccessCapability::EDIT,
            Permission::DELETE => AccessCapability::TRASH,
            default => null,
        };

        if ($user->getRole() === Role::ADMIN) {
            if ($capability !== null && $this->access !== null) {
                $this->access->isGranted($capability, $user, $unit);
            }
            return true;
        }

        if ($this->access !== null && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            return $capability !== null
                && $this->access->isGranted($capability, $user, $unit);
        }

        $isGranted = match ($permission) {
            Permission::READ => $this->canRead($user, $unit),
            Permission::DELETE => $this->canDelete($user, $unit),
            Permission::EDIT => $this->canEdit($user, $unit),
            default =>  false
        };

        if ($capability !== null) {
            $this->access?->compareLegacyDecision($isGranted, $capability, $user, $unit);
        }

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|AbstractDataUnitEntity $unit
    ): void {
        if (is_string($unit)) {
            $unit = $this->getItem($unit);
        }

        if (!$this->isGranted($permission, $user, $unit)) {
            if (
                $permission === Permission::READ
                || !$this->isCurrentWorkspace($user, $unit)
                || !$this->isGranted(Permission::READ, $user, $unit)
            ) {
                throw new NotFoundException();
            }

            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canDelete(
        UserEntity $user,
        AbstractDataUnitEntity $unit
    ): bool {
        $ws = $unit->getWorkspace();
        $owner = $unit->getUser();

        if (!$owner || !$ws || !$this->isCurrentWorkspace($user, $unit)) {
            // This is either a system unit or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Unit owners can delete their units.
            return true;
        }

        if ($ws->getOwner()->getId()->equals($user->getId())) {
            // Workspace admins can delete any unit.
            return true;
        }

        return false;
    }

    private function canEdit(
        UserEntity $user,
        AbstractDataUnitEntity $unit
    ): bool {
        $ws = $unit->getWorkspace();
        $owner = $unit->getUser();

        if (!$owner || !$ws || !$this->isCurrentWorkspace($user, $unit)) {
            // This is either a system unit or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Unit owners can edit their units.
            return true;
        }

        return false;
    }

    private function canRead(
        UserEntity $user,
        AbstractDataUnitEntity $unit
    ): bool {
        $ws = $unit->getWorkspace();
        $owner = $unit->getUser();

        if (!$owner || !$ws || !$this->isCurrentWorkspace($user, $unit)) {
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            return true;
        }

        return $unit->getVisibility() !== \Ai\Domain\ValueObjects\Visibility::PRIVATE
            && $ws->hasUser($user);
    }

    private function isCurrentWorkspace(
        UserEntity $user,
        AbstractDataUnitEntity $unit
    ): bool {
        return $unit->getWorkspace()?->getId()->equals(
            $user->getCurrentWorkspace()->getId()
        ) ?? false;
    }

    private function getItem(string $id): AbstractDataUnitEntity
    {
        try {
            $cmd = new ReadDataUnitCommand($id);

            /** @var AbstractDataUnitEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (DataUnitNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        return $item;
    }
}
