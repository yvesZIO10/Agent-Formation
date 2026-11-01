<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Voice\Application\Commands\ReadVoiceCommand;
use Voice\Domain\Entities\VoiceEntity;
use Voice\Domain\Exceptions\VoiceNotFoundException;
use Voice\Domain\Services\VoiceUsagePolicy;
use Workspace\Domain\Entities\WorkspaceEntity;
use User\Domain\ValueObjects\Role;

class VoiceAccessControl
{
    public const DELETE = 'delete';

    public function __construct(
        private Dispatcher $dispatcher,
        private ?VoiceUsagePolicy $usagePolicy = null,
        private ?AccessDecisionService $access = null,
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|VoiceEntity $voice,
        ?WorkspaceEntity $targetWorkspace = null,
    ): bool {
        if (is_string($voice)) {
            $voice = $this->getItem($voice);
        }

        $capability = match ($permission) {
            Permission::VOICE_USE => AccessCapability::USE,
            Permission::VOICE_EDIT => AccessCapability::EDIT,
            Permission::VOICE_DELETE => AccessCapability::TRASH,
            default => null,
        };

        if ($user->getRole() === Role::ADMIN) {
            if ($capability !== null && $this->access !== null) {
                $this->access->isGranted($capability, $user, $voice);
            }
            return true;
        }

        if ($this->access !== null && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            return $capability !== null
                && $this->access->isGranted($capability, $user, $voice);
        }

        $isGranted = match ($permission) {
            Permission::VOICE_DELETE => $this->canDelete($user, $voice),
            Permission::VOICE_EDIT => $this->canEdit($user, $voice),
            Permission::VOICE_USE => $this->canUse(
                $user,
                $voice,
                $targetWorkspace
            ),
            default =>  false
        };

        if ($capability !== null) {
            $this->access?->compareLegacyDecision($isGranted, $capability, $user, $voice);
        }

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|VoiceEntity $voice,
        ?WorkspaceEntity $targetWorkspace = null,
    ): void {
        if (
            !$this->isGranted(
                $permission,
                $user,
                $voice,
                $targetWorkspace
            )
        ) {
            $resolvedVoice = is_string($voice) ? $this->getItem($voice) : $voice;
            $readable = $this->access !== null
                && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE
                    ? $this->access->isGranted(AccessCapability::READ, $user, $resolvedVoice)
                    : $this->isLegacyReadable($user, $resolvedVoice, $targetWorkspace);
            if (!$readable) {
                throw new NotFoundException();
            }
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    private function isLegacyReadable(
        UserEntity $user,
        VoiceEntity $voice,
        ?WorkspaceEntity $targetWorkspace,
    ): bool {
        return $this->canUse($user, $voice, $targetWorkspace);
    }

    private function canDelete(
        UserEntity $user,
        VoiceEntity $voice
    ): bool {
        $ws = $voice->getWorkspace();
        $owner = $voice->getUser();

        if (!$owner || !$ws) {
            // This is either a system voice or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Voice owners can delete their voices.
            return true;
        }

        if ($ws->getOwner()->getId()->equals($user->getId())) {
            // Workspace admins can delete any voice.
            return true;
        }

        return false;
    }

    private function canEdit(
        UserEntity $user,
        VoiceEntity $voice
    ): bool {
        $ws = $voice->getWorkspace();
        $owner = $voice->getUser();

        if (!$owner || !$ws) {
            // This is either a system voice or belongs to someone else.
            return false;
        }

        if ($owner->getId()->equals($user->getId())) {
            // Voice owners can edit their voices.
            return true;
        }

        return false;
    }

    private function canUse(
        UserEntity $user,
        VoiceEntity $voice,
        ?WorkspaceEntity $targetWorkspace = null,
    ): bool {
        return ($this->usagePolicy ?? new VoiceUsagePolicy())->isGranted(
            $user,
            $voice,
            $targetWorkspace
        );
    }

    private function getItem(string $id): VoiceEntity
    {
        try {
            $cmd = new ReadVoiceCommand($id);

            /** @var VoiceEntity */
            $item = $this->dispatcher->dispatch($cmd);
        } catch (VoiceNotFoundException $th) {
            throw new NotFoundException(previous: $th);
        }

        return $item;
    }
}
