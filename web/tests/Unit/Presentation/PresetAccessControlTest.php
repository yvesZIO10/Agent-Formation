<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\PresetAccessControl;
use Presentation\Exceptions\NotFoundException;
use Preset\Domain\Entities\PresetEntity;
use Preset\Domain\ValueObjects\Scope;
use Preset\Domain\ValueObjects\Title;
use Preset\Domain\ValueObjects\Type;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Tests\Support\Fixtures;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

/**
 * Who may read, run, edit and delete a template. The rules read simply, which
 * is exactly why nobody had written them down: a template shared with a
 * workspace must not become editable by everyone in it.
 */
final class PresetAccessControlTest extends TestCase
{
    public function testASystemTemplateIsUsableByAnyoneAndEditableByNoOne(): void
    {
        [$user] = Fixtures::userAndWorkspace();
        $preset = $this->preset(Scope::SYSTEM);

        $ac = $this->control();

        self::assertTrue($ac->isGranted(Permission::PRESET_READ, $user, $preset));
        self::assertTrue($ac->isGranted(Permission::PRESET_USE, $user, $preset));

        // Not even its owner: a system template belongs to the catalogue.
        self::assertFalse($ac->isGranted(Permission::PRESET_EDIT, $user, $preset));
        self::assertFalse($ac->isGranted(Permission::PRESET_DELETE, $user, $preset));
    }

    public function testAPrivateTemplateIsInvisibleToAnyoneElse(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $stranger = $this->otherUser();

        $preset = $this->preset(Scope::USER)->setOwner($workspace, $owner);
        $ac = $this->control();

        self::assertTrue($ac->isGranted(Permission::PRESET_EDIT, $owner, $preset));
        self::assertFalse($ac->isGranted(Permission::PRESET_READ, $stranger, $preset));
    }

    public function testAWorkspaceTemplateIsReadableByMembersAndEditableByItsOwner(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $stranger = $this->otherUser();

        $preset = $this->preset(Scope::WORKSPACE)->setOwner($workspace, $owner);
        $ac = $this->control();

        self::assertTrue($ac->isGranted(Permission::PRESET_USE, $owner, $preset));
        self::assertTrue($ac->isGranted(Permission::PRESET_EDIT, $owner, $preset));

        // Sharing a template with a workspace is not handing it over.
        self::assertFalse($ac->isGranted(Permission::PRESET_READ, $stranger, $preset));
        self::assertFalse($ac->isGranted(Permission::PRESET_EDIT, $stranger, $preset));
    }

    public function testSomethingYouCannotReadIsReportedAsMissing(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $preset = $this->preset(Scope::USER)->setOwner($workspace, $owner);

        // Not "forbidden": telling a stranger it exists is already telling
        // them something.
        $this->expectException(NotFoundException::class);

        $this->control()->denyUnlessGranted(
            Permission::PRESET_EDIT,
            $this->otherUser(),
            $preset
        );
    }

    private function preset(Scope $scope): PresetEntity
    {
        return (new PresetEntity(Type::COMPLETION, new Title('Modèle')))
            ->setScope($scope);
    }

    private function otherUser(): UserEntity
    {
        return new UserEntity(
            new Email('stranger@example.test'),
            new FirstName('Stran'),
            new LastName('Ger')
        );
    }

    private function control(): PresetAccessControl
    {
        return new PresetAccessControl($this->createMock(Dispatcher::class));
    }
}
