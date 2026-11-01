<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use ArrayIterator;
use Easy\Http\Message\StatusCode;
use PHPUnit\Framework\TestCase;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\AccessControls\VoiceAccessControl;
use Presentation\Exceptions\HttpException;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use Voice\Domain\Entities\VoiceEntity;
use Ai\Domain\ValueObjects\Visibility;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * US-105: what belongs to a workspace is out of reach of the members of
 * another workspace, for presets and for voices.
 */
final class CrossWorkspaceAccessControlTest extends TestCase
{
    private UserEntity $owner;
    private UserEntity $colleague;
    private UserEntity $outsider;
    private WorkspaceEntity $workspace;

    protected function setUp(): void
    {
        $this->owner = $this->user('owner');
        $this->colleague = $this->user('colleague');
        $this->outsider = $this->user('outsider');
        $this->workspace = $this->owner->getCurrentWorkspace();
        $this->workspace->addUser($this->colleague);
    }

    public function testWorkspacePresetIsReadByItsMembersOnly(): void
    {
        $preset = $this->preset(Scope::WORKSPACE, $this->colleague);
        $control = $this->presets();

        foreach ([Permission::PRESET_READ, Permission::PRESET_USE] as $permission) {
            self::assertTrue($control->isGranted($permission, $this->owner, $preset));
            self::assertTrue($control->isGranted($permission, $this->colleague, $preset));
            self::assertFalse($control->isGranted($permission, $this->outsider, $preset));
        }
    }

    public function testWorkspacePresetIsChangedByItsAuthorOrTheWorkspaceOwnerOnly(): void
    {
        $author = $this->user('author');
        $this->workspace->addUser($author);
        $preset = $this->preset(Scope::WORKSPACE, $author);
        $control = $this->presets();

        foreach ([Permission::PRESET_EDIT, Permission::PRESET_DELETE] as $permission) {
            self::assertTrue($control->isGranted($permission, $author, $preset));
            self::assertTrue($control->isGranted($permission, $this->owner, $preset));
            self::assertFalse($control->isGranted($permission, $this->colleague, $preset));
            self::assertFalse($control->isGranted($permission, $this->outsider, $preset));
        }
    }

    public function testPersonalPresetIsInvisibleToEveryoneElse(): void
    {
        $preset = $this->preset(Scope::USER, $this->colleague);
        $control = $this->presets();

        self::assertTrue($control->isGranted(Permission::PRESET_READ, $this->colleague, $preset));
        self::assertFalse($control->isGranted(Permission::PRESET_READ, $this->owner, $preset));
        self::assertFalse($control->isGranted(Permission::PRESET_READ, $this->outsider, $preset));
        self::assertFalse($control->isGranted(Permission::PRESET_EDIT, $this->owner, $preset));
    }

    public function testSystemPresetIsReadByAllAndChangedByNobodyHere(): void
    {
        $preset = $this->preset(Scope::SYSTEM, null);
        $control = $this->presets();

        self::assertTrue($control->isGranted(Permission::PRESET_USE, $this->outsider, $preset));
        self::assertFalse($control->isGranted(Permission::PRESET_EDIT, $this->owner, $preset));
        self::assertFalse($control->isGranted(Permission::PRESET_DELETE, $this->owner, $preset));
    }

    public function testPermissionOfAnotherKindIsNeverGranted(): void
    {
        $preset = $this->preset(Scope::WORKSPACE, $this->owner);

        self::assertFalse($this->presets()->isGranted(Permission::WORKSPACE_MANAGE, $this->owner, $preset));
        self::assertFalse($this->voices()->isGranted(
            Permission::PRESET_EDIT,
            $this->owner,
            $this->voice(Visibility::WORKSPACE, $this->owner),
        ));
    }

    /**
     * The V5.1 answers an outsider, who may not even read the item, with
     * "not found": the refusal does not reveal that the item exists.
     */
    public function testRefusalIsANotFoundAnswerForAnOutsider(): void
    {
        try {
            $this->presets()->denyUnlessGranted(
                Permission::PRESET_EDIT,
                $this->outsider,
                $this->preset(Scope::WORKSPACE, $this->owner),
            );
            self::fail('An outsider edited a workspace preset.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::NOT_FOUND, $exception->statusCode);
        }

        try {
            $this->voices()->denyUnlessGranted(
                Permission::VOICE_DELETE,
                $this->outsider,
                $this->voice(Visibility::WORKSPACE, $this->owner),
            );
            self::fail('An outsider deleted a workspace voice.');
        } catch (HttpException $exception) {
            self::assertSame(StatusCode::NOT_FOUND, $exception->statusCode);
        }
    }

    public function testWorkspaceVoiceIsUsedByItsMembersOnly(): void
    {
        $voice = $this->voice(Visibility::WORKSPACE, $this->colleague);
        $control = $this->voices();

        self::assertTrue($control->isGranted(Permission::VOICE_USE, $this->owner, $voice));
        self::assertTrue($control->isGranted(Permission::VOICE_USE, $this->colleague, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_USE, $this->outsider, $voice));
    }

    public function testPrivateVoiceIsUsedByItsOwnerOnly(): void
    {
        $voice = $this->voice(Visibility::PRIVATE, $this->colleague);
        $control = $this->voices();

        self::assertTrue($control->isGranted(Permission::VOICE_USE, $this->colleague, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_USE, $this->owner, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_USE, $this->outsider, $voice));
    }

    public function testVoiceOfOneWorkspaceCannotBeUsedFromAnother(): void
    {
        $voice = $this->voice(Visibility::WORKSPACE, $this->colleague);
        $elsewhere = $this->outsider->getCurrentWorkspace();

        // The colleague is a member of the voice's workspace, but asks to
        // use it for work billed to another workspace.
        self::assertFalse($this->voices()->isGranted(Permission::VOICE_USE, $this->colleague, $voice, $elsewhere));
        self::assertTrue($this->voices()->isGranted(Permission::VOICE_USE, $this->colleague, $voice, $this->workspace));
    }

    public function testPublicVoiceIsUsedByAllButChangedByNobody(): void
    {
        $voice = $this->createStub(VoiceEntity::class);
        $voice->method('getVisibility')->willReturn(Visibility::PUBLIC);
        $voice->method('getWorkspace')->willReturn(null);
        $voice->method('getUser')->willReturn(null);
        $control = $this->voices();

        self::assertTrue($control->isGranted(Permission::VOICE_USE, $this->outsider, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_EDIT, $this->owner, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_DELETE, $this->owner, $voice));
    }

    public function testVoiceIsEditedByItsOwnerAndDeletedByItsOwnerOrTheWorkspaceOwner(): void
    {
        $voice = $this->voice(Visibility::WORKSPACE, $this->colleague);
        $control = $this->voices();

        self::assertTrue($control->isGranted(Permission::VOICE_EDIT, $this->colleague, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_EDIT, $this->owner, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_EDIT, $this->outsider, $voice));

        self::assertTrue($control->isGranted(Permission::VOICE_DELETE, $this->colleague, $voice));
        self::assertTrue($control->isGranted(Permission::VOICE_DELETE, $this->owner, $voice));
        self::assertFalse($control->isGranted(Permission::VOICE_DELETE, $this->outsider, $voice));
    }

    private function presets(): PresetAccessControl
    {
        return new PresetAccessControl($this->createStub(Dispatcher::class));
    }

    private function voices(): VoiceAccessControl
    {
        return new VoiceAccessControl($this->createStub(Dispatcher::class));
    }

    private function preset(Scope $scope, ?UserEntity $author): PresetEntity
    {
        $preset = $this->createStub(PresetEntity::class);
        $preset->method('getScope')->willReturn($scope);
        $preset->method('getUser')->willReturn($author);
        $preset->method('getWorkspace')->willReturn($scope === Scope::WORKSPACE ? $this->workspace : null);

        return $preset;
    }

    private function voice(Visibility $visibility, UserEntity $owner): VoiceEntity
    {
        $voice = $this->createStub(VoiceEntity::class);
        $voice->method('getVisibility')->willReturn($visibility);
        $voice->method('getUser')->willReturn($owner);
        $voice->method('getWorkspace')->willReturn($this->workspace);

        return $voice;
    }

    private function user(string $name): UserEntity
    {
        return new UserEntity(new Email($name . '@example.test'), new FirstName('Test'), new LastName('Person'));
    }
}
