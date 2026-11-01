<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Ai\Domain\ValueObjects\Visibility;
use Assistant\Application\Commands\ReadAssistantCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\ValueObjects\Status;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Shared\Infrastructure\Services\WorkspaceModelAccessService;
use User\Domain\ValueObjects\Role;

class AssistantAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher,
        private WorkspaceModelAccessService $modelAccess,
        private ?AccessDecisionService $access = null,
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|AssistantEntity $assistant
    ): bool {
        if (is_string($assistant)) {
            $assistant = $this->getItem($assistant);
        }

        $capability = match ($permission) {
            Permission::ASSISTANT_USE => AccessCapability::USE,
            Permission::ASSISTANT_EDIT => AccessCapability::EDIT,
            Permission::ASSISTANT_DELETE => AccessCapability::TRASH,
            default => null,
        };

        if ($user->getRole() === Role::ADMIN) {
            if ($capability !== null && $this->access !== null) {
                $this->access->isGranted($capability, $user, $assistant);
            }
            return true;
        }

        if ($this->access !== null && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            $publicUse = $permission === Permission::ASSISTANT_USE
                && $assistant->getVisibility() === Visibility::PUBLIC;
            if (
                $capability === null
                || (!$publicUse && !$this->access->isGranted($capability, $user, $assistant))
            ) {
                return false;
            }

            return $permission !== Permission::ASSISTANT_USE
                || ($assistant->getStatus() === Status::ACTIVE && $this->isPlanGranted($user, $assistant));
        }

        $isGranted = match ($permission) {
            Permission::ASSISTANT_DELETE => $this->canDelete($user, $assistant),
            Permission::ASSISTANT_EDIT => $this->canEdit($user, $assistant),
            Permission::ASSISTANT_USE => $this->canUse($user, $assistant),
            default =>  false
        };

        if ($capability !== null) {
            $this->access?->compareLegacyDecision($isGranted, $capability, $user, $assistant);
        }

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|AssistantEntity $assistant
    ): void {
        if (is_string($assistant)) {
            $assistant = $this->getItem($assistant);
        }

        if ($user->getRole() === Role::ADMIN) {
            $this->isGranted($permission, $user, $assistant);
            return;
        }

        if ($permission === Permission::ASSISTANT_USE) {
            $readable = $this->access !== null
                && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
                    ? ($assistant->getVisibility() === Visibility::PUBLIC
                        || $this->access->isGranted(AccessCapability::READ, $user, $assistant))
                    : $this->isVisibilityAccessible($user, $assistant);
            if (!$readable) {
                throw new NotFoundException();
            }

            if ($assistant->getStatus() !== Status::ACTIVE) {
                throw new HttpException(
                    'This assistant is inactive.',
                    StatusCode::FORBIDDEN,
                    errorCode: 'assistant_inactive'
                );
            }

            if (!$this->isPlanGranted($user, $assistant)) {
                throw new HttpException(
                    'This assistant isn’t included in your plan.',
                    StatusCode::FORBIDDEN,
                    errorCode: 'assistant_not_granted'
                );
            }

            return;
        }

        if (!$this->isGranted($permission, $user, $assistant)) {
            $readable = $this->access !== null
                && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
                    ? $this->access->isGranted(AccessCapability::READ, $user, $assistant)
                    : $this->isVisibilityAccessible($user, $assistant);
            if (
                !$this->isSameWorkspace($user, $assistant)
                || !$readable
            ) {
                throw new NotFoundException();
            }

            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function canDelete(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $ws = $assistant->getWorkspace();
        $owner = $assistant->getUser();

        if (!$owner || !$ws || !$this->isSameWorkspace($user, $assistant)) {
            // This is either a system assistant or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Assistant owners can delete their assistants.
            return true;
        }

        if ($ws->getOwner()->getId()->equals($user->getId())) {
            // Workspace admins can delete any assistant.
            return true;
        }

        return false;
    }

    private function canEdit(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $ws = $assistant->getWorkspace();
        $owner = $assistant->getUser();

        if (!$owner || !$ws || !$this->isSameWorkspace($user, $assistant)) {
            // This is either a system assistant or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Assistant owners can edit their assistants.
            return true;
        }

        return false;
    }

    private function canUse(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        return $assistant->getStatus() === Status::ACTIVE
            && $this->isVisibilityAccessible($user, $assistant)
            && $this->isPlanGranted($user, $assistant);
    }

    private function isVisibilityAccessible(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $ws = $assistant->getWorkspace();
        $owner = $assistant->getUser();
        $visibility = $assistant->getVisibility();

        if ($visibility === Visibility::PUBLIC) {
            return true;
        }

        if (!$ws || !$this->isSameWorkspace($user, $assistant)) {
            return false;
        }

        if ($visibility === Visibility::WORKSPACE) {
            return $ws->hasUser($user);
        }

        return $visibility === Visibility::PRIVATE
            && $owner?->getId()->equals($user->getId());
    }

    private function isPlanGranted(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        $workspace = $user->getCurrentWorkspace();
        $subscription = $workspace->getSubscription();

        if (!$subscription) {
            return false;
        }

        $config = $subscription->getPlan()->getConfig();
        $assistantWorkspace = $assistant->getWorkspace();
        $isWorkspaceCustom = $assistant->getUser() !== null
            && $assistantWorkspace !== null
            && $assistantWorkspace->getId()->equals($workspace->getId());

        if ($isWorkspaceCustom) {
            if (!$config->chat->isEnabled || $config->chat->cap === 0) {
                return false;
            }
        } else {
            $allowed = $config->assistants;
            if (
                $allowed !== null
                && !in_array((string) $assistant->getId(), $allowed, true)
            ) {
                return false;
            }
        }

        // The recommended model is a hint the chat never enforces (generation
        // always runs on the model the request names), yet a disabled or
        // retired one blocked the assistant with "not included in your plan"
        // while the picker still showed it as granted. The hint is surfaced
        // as `unavailable_recommended_model` in the editor instead.
        return true;
    }

    private function isSameWorkspace(
        UserEntity $user,
        AssistantEntity $assistant
    ): bool {
        return $assistant->getWorkspace()?->getId()->equals(
            $user->getCurrentWorkspace()->getId()
        ) ?? false;
    }

    private function getItem(string $id): AssistantEntity
    {
        try {
            $cmd = new ReadAssistantCommand($id);

            /** @var AssistantEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (AssistantNotFoundException $th) {
            // Continuing a thread whose assistant was deleted returned a bare
            // "Resource not found"; name the field so the client can reset it.
            throw new NotFoundException(
                'This assistant no longer exists.',
                'assistant_id',
                $th
            );
        }

        return $item;
    }
}
