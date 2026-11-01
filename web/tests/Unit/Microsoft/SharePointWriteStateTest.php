<?php

declare(strict_types=1);

namespace Tests\Unit\Microsoft;

use DateTimeImmutable;
use DomainException;
use File\Domain\Entities\FileEntity;
use File\Domain\ValueObjects\ObjectKey;
use File\Domain\ValueObjects\Size;
use File\Domain\ValueObjects\Storage;
use File\Domain\ValueObjects\Url;
use Dataset\Domain\Entities\FileUnitEntity;
use Microsoft\Application\Security\MasterKeyProviderInterface;
use Microsoft\Domain\Entities\SharePointWriteOperationEntity;
use Microsoft\Domain\Entities\MicrosoftTenantConnectionEntity;
use Microsoft\Domain\Entities\SharePointBindingEntity;
use Microsoft\Domain\Entities\SharePointDriveSelectionEntity;
use Microsoft\Domain\Entities\SharePointSiteConnectionEntity;
use Microsoft\Domain\ValueObjects\SharePointWriteAction;
use Microsoft\Domain\ValueObjects\SharePointWriteState;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;
use Microsoft\Domain\ValueObjects\SelectedGrantRole;
use Microsoft\Application\SharePoint\SharePointUrlPolicy;
use Microsoft\Infrastructure\Write\EnvelopeSharePointUploadSessionVault;
use PHPUnit\Framework\TestCase;
use User\Domain\Entities\UserEntity;
use User\Domain\ValueObjects\Email;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\ValueObjects\WorkFolderType;
use Workspace\Domain\ValueObjects\Name;

final class SharePointWriteStateTest extends TestCase
{
    public function testAmbiguousWriteIsNeverReportedAsSuccess(): void
    {
        [$binding, $actor] = $this->fixture();
        $operation = new SharePointWriteOperationEntity($binding, $actor, SharePointWriteAction::CREATE_FOLDER, 'root-id', 'Reports', 'write:0123456789abcdef');
        $operation->authorize();
        $operation->start();
        $operation->unknown();
        self::assertSame(SharePointWriteState::UNKNOWN_OUTCOME, $operation->getState());
        self::assertSame('UNKNOWN_OUTCOME', $operation->getErrorCode());
    }

    public function testUploadSessionIsEncryptedWorkspaceBoundAndDestroyed(): void
    {
        [$binding, $actor] = $this->fixture();
        $source = new FileUnitEntity(new FileEntity(
            new Storage('private'),
            new ObjectKey('uploads/source.pdf'),
            new Url(),
            new Size(15000000),
        ));
        $source->setOwner($binding->getWorkspace(), $actor);
        $operation = new SharePointWriteOperationEntity(
            $binding,
            $actor,
            SharePointWriteAction::UPLOAD_FILE,
            'root-id',
            'report.pdf',
            'upload:0123456789abcdef',
            $source,
            str_repeat('a', 64),
            'application/pdf',
            15000000,
        );
        $operation->authorize();
        $operation->start();
        $keys = new class implements MasterKeyProviderInterface {
            public function currentVersion(): string
            {
                return 'v1';
            }
            public function keyForVersion(string $version): string
            {
                return hash('sha256', $version, true);
            }
        };
        $vault = new EnvelopeSharePointUploadSessionVault($keys);
        $url = 'https://tenant.sharepoint.com/upload/session-secret';
        $vault->store($operation, $url, new DateTimeImmutable('+1 hour'));

        self::assertStringNotContainsString($url, serialize($operation->encryptedUploadSession()));
        self::assertSame($url, $vault->retrieveForUse($binding->getWorkspace()->getId(), $operation)
            ->use(static fn(string $value): string => $value));
        $vault->destroy($binding->getWorkspace()->getId(), $operation);
        self::assertNull($operation->encryptedUploadSession());
        $vault->store($operation, $url, new DateTimeImmutable('+1 hour'));
        $this->expectException(DomainException::class);
        $vault->retrieveForUse(new \Shared\Domain\ValueObjects\Id(), $operation);
    }

    public function testTerminalWriteCannotBeCancelledOrReclassified(): void
    {
        [$binding, $actor] = $this->fixture();
        $operation = new SharePointWriteOperationEntity(
            $binding,
            $actor,
            SharePointWriteAction::CREATE_FOLDER,
            'root-id',
            'Reports',
            'terminal:0123456789abcdef',
        );
        $operation->authorize();
        $operation->start();
        $operation->unknown();
        $this->expectException(DomainException::class);
        $operation->cancel();
    }

    /** @return array{SharePointBindingEntity,UserEntity} */
    private function fixture(): array
    {
        $actor = new UserEntity(new Email('owner@example.test'), new FirstName('Owner'), new LastName('User'));
        $workspace = $actor->createWorkspace(new Name('Enterprise'));
        $connection = new MicrosoftTenantConnectionEntity($workspace, new MicrosoftTenantId('11111111-1111-4111-8111-111111111111'));
        $connection->activate();
        $urls = new SharePointUrlPolicy();
        $site = new SharePointSiteConnectionEntity($workspace, $connection, 'site-id', 'https://tenant.sharepoint.com/sites/team', $urls);
        $site->verify(SelectedGrantRole::WRITE, SelectedGrantRole::READ);
        $drive = new SharePointDriveSelectionEntity($site, 'drive-id', 'Documents', 'https://tenant.sharepoint.com/sites/team/Documents', $urls, 'root-id');
        $folder = new WorkFolderEntity($workspace, WorkFolderType::CLIENT, 'Client', $actor);
        return [new SharePointBindingEntity($folder, $site, $drive, 'root-id', '/'), $actor];
    }
}
