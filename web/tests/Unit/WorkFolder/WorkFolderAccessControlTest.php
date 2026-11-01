<?php

declare(strict_types=1);

namespace Tests\Unit\WorkFolder;

use PHPUnit\Framework\TestCase;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\WorkFolderAccessControl;
use Tests\Support\Fixtures;
use User\Domain\ValueObjects\Role;

final class WorkFolderAccessControlTest extends TestCase
{
    public function testWorkspaceMemberCanReadAndEditButCannotDelete(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        [$member] = Fixtures::userAndWorkspace();
        $workspace->addUser($member);
        $access = new WorkFolderAccessControl();

        self::assertTrue($access->isGranted(Permission::WORK_FOLDER_READ, $member, $workspace));
        self::assertTrue($access->isGranted(Permission::WORK_FOLDER_EDIT, $member, $workspace));
        self::assertFalse($access->isGranted(Permission::WORK_FOLDER_DELETE, $member, $workspace));
    }

    public function testWorkspaceOwnerCanDeleteWorkFolders(): void
    {
        [$owner, $workspace] = Fixtures::userAndWorkspace();
        $access = new WorkFolderAccessControl();

        self::assertTrue($access->isGranted(Permission::WORK_FOLDER_DELETE, $owner, $workspace));
    }

    public function testExternalUserCannotReadWorkspaceWorkFolders(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        [$external] = Fixtures::userAndWorkspace();
        $access = new WorkFolderAccessControl();

        self::assertFalse($access->isGranted(Permission::WORK_FOLDER_READ, $external, $workspace));
    }

    public function testPlatformAdminCanDeleteAnyWorkspaceWorkFolders(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        [$admin] = Fixtures::userAndWorkspace();
        $admin->setRole(Role::ADMIN);
        $access = new WorkFolderAccessControl();

        self::assertTrue($access->isGranted(Permission::WORK_FOLDER_DELETE, $admin, $workspace));
    }

}
