<?php

declare(strict_types=1);

namespace Presentation\AccessControls;

use Access\Domain\Services\AccessDecisionService;
use Access\Domain\ValueObjects\AccessCapability;
use Access\Domain\ValueObjects\AccessPolicyMode;
use Easy\Http\Message\StatusCode;
use Presentation\Exceptions\HttpException;
use Presentation\Exceptions\NotFoundException;
use Preset\Application\Commands\ReadPresetCommand;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\Exceptions\PresetNotFoundException;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Status;
use Preset\Domain\ValueObjects\Type;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Role;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * Two questions about a preset.
 *
 * - isGranted() / denyUnlessGranted(): may this *user* read, use, edit or
 *   delete it? Scope and ownership rules (system, workspace and personal
 *   presets), routed through the access decision service.
 * - planGrants() / denyUnlessPlanGrants(): may this *workspace* run it? Three
 *   gates, and the order matters -- an inactive or wrong-typed preset is a
 *   404 (it should not appear to exist), a plan restriction is a 403 (it
 *   exists, you cannot have it).
 */
class PresetAccessControl
{
    public function __construct(
        private Dispatcher $dispatcher,
        private ?AccessDecisionService $access = null,
    ) {
    }

    public function isGranted(
        Permission $permission,
        UserEntity $user,
        string|PresetEntity $preset
    ): bool {
        if (is_string($preset)) {
            $preset = $this->getItem($preset);
        }

        $capability = match ($permission) {
            Permission::PRESET_READ => AccessCapability::READ,
            Permission::PRESET_USE => AccessCapability::USE,
            Permission::PRESET_EDIT => AccessCapability::EDIT,
            Permission::PRESET_DELETE => AccessCapability::TRASH,
            default => null,
        };

        if ($user->getRole() === Role::ADMIN) {
            if ($capability !== null && $this->access !== null) {
                $this->access->isGranted($capability, $user, $preset);
            }
            return true;
        }

        if ($this->access !== null && AccessPolicyMode::current() === AccessPolicyMode::ENFORCE) {
            return $capability !== null
                && $this->access->isGranted($capability, $user, $preset);
        }

        $isGranted = match ($permission) {
            Permission::PRESET_DELETE => $this->canDelete($user, $preset),
            Permission::PRESET_EDIT => $this->canEdit($user, $preset),
            Permission::PRESET_READ,
            Permission::PRESET_USE => $this->canRead($user, $preset),
            default => false,
        };
        if ($capability !== null) {
            $this->access?->compareLegacyDecision($isGranted, $capability, $user, $preset);
        }

        return $isGranted;
    }

    public function denyUnlessGranted(
        Permission $permission,
        UserEntity $user,
        string|PresetEntity $preset
    ): void {
        if (!$this->isGranted($permission, $user, $preset)) {
            if (
                $permission === Permission::PRESET_READ
                || !$this->isGranted(Permission::PRESET_READ, $user, $preset)
            ) {
                throw new NotFoundException();
            }
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }
    }

    /**
     * @throws NotFoundException when the preset is missing, inactive, or not
     *         of the expected type
     * @throws HttpException 403 when the plan withholds the preset or, for a
     *         locked preset, the model it pins
     */
    public function denyUnlessPlanGrants(
        string|PresetEntity $preset,
        WorkspaceEntity $workspace,
        Type $expectedType
    ): PresetEntity {
        $preset = is_string($preset) ? $this->getItem($preset) : $preset;

        if (
            $preset->getType() !== $expectedType
            || $preset->getStatus() !== Status::ACTIVE
        ) {
            throw new NotFoundException(param: 'preset');
        }

        if (!self::grants($preset, $workspace)) {
            throw new HttpException(statusCode: StatusCode::FORBIDDEN);
        }

        return $preset;
    }

    public function planGrants(
        string|PresetEntity $preset,
        WorkspaceEntity $workspace,
        Type $expectedType
    ): bool {
        try {
            $this->denyUnlessPlanGrants($preset, $workspace, $expectedType);
        } catch (HttpException) {
            return false;
        }

        return true;
    }

    /**
     * Whether the plan lets this workspace run this preset.
     *
     * Static and shared so that the tile the user sees and the check that
     * refuses the request cannot drift apart: PresetResource calls this to
     * decide whether to draw the padlock, and denyUnlessPlanGrants() calls it
     * to decide whether to allow the run.
     */
    public static function grants(
        PresetEntity $preset,
        WorkspaceEntity $workspace
    ): bool {
        $config = $workspace->getSubscription()?->getPlan()->getConfig();

        // The plan may whitelist presets. Mirrors the check the writer wizard
        // makes in PresetConversationApi.
        if (
            $config
            && $config->presets !== null
            && !in_array(
                $preset->getId()->getValue()->toString(),
                $config->presets,
                true
            )
        ) {
            return false;
        }

        return self::grantsModel($preset, $workspace);
    }

    /**
     * A locked preset runs on the model its author pinned and no other, so
     * the workspace must be granted that model -- otherwise a plan could
     * reach any model at all by going through a template, and the model
     * entitlements that price the plans would mean nothing.
     *
     * An unlocked preset only *suggests* a model; the user picks, and
     * GenerateImageCommandHandler checks that pick on its own.
     */
    private static function grantsModel(
        PresetEntity $preset,
        WorkspaceEntity $workspace
    ): bool {
        if (!$preset->isLocked()) {
            return true;
        }

        $model = $preset->getModel();

        if (!$model->value) {
            return true;
        }

        return $workspace->isModelGranted($model);
    }

    private function canRead(UserEntity $user, PresetEntity $preset): bool
    {
        return match ($preset->getScope()) {
            Scope::SYSTEM => true,
            Scope::USER => $preset->getUser()?->getId()->equals($user->getId()) ?? false,
            Scope::WORKSPACE => $this->isWorkspaceMember($user, $preset),
        };
    }

    private function canEdit(UserEntity $user, PresetEntity $preset): bool
    {
        if ($preset->getScope() === Scope::SYSTEM) {
            return false;
        }

        if ($preset->getUser()?->getId()->equals($user->getId())) {
            return true;
        }

        return $preset->getScope() === Scope::WORKSPACE
            && $preset->getWorkspace()?->getOwner()->getId()->equals($user->getId()) === true;
    }

    private function canDelete(UserEntity $user, PresetEntity $preset): bool
    {
        return $this->canEdit($user, $preset);
    }

    private function isWorkspaceMember(UserEntity $user, PresetEntity $preset): bool
    {
        $workspace = $preset->getWorkspace();
        if (!$workspace) {
            return false;
        }

        if ($workspace->getOwner()->getId()->equals($user->getId())) {
            return true;
        }

        foreach ($workspace->getUsers() as $member) {
            if ($member->getId()->equals($user->getId())) {
                return true;
            }
        }

        return false;
    }

    private function getItem(string $id): PresetEntity
    {
        try {
            /** @var PresetEntity */
            return $this->dispatcher->dispatch(new ReadPresetCommand($id));
        } catch (PresetNotFoundException $th) {
            throw new NotFoundException(param: 'preset', previous: $th);
        }
    }
}
