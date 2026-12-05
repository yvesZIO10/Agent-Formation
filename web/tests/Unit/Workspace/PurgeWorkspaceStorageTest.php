<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Agent\Infrastructure\MediaStore;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Tests\Support\Fixtures;
use Workspace\Domain\Events\WorkspaceDeletedEvent;
use Workspace\Domain\Events\WorkspaceDeletingEvent;
use Workspace\Infrastructure\Listeners\PurgeWorkspaceStorage;

/** A deleted company leaves nothing in storage, and storage never stops its deletion. */
final class PurgeWorkspaceStorageTest extends TestCase
{
    public function testEveryObjectOfTheCompanyGoesOnceItsRowsAreGone(): void
    {
        [, $workspace] = Fixtures::userAndWorkspace();
        $id = (string) $workspace->getId();
        $deleted = [];

        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('fetchAllAssociative')->willReturn([
            ['storage' => 'private', 'object_key' => "conversations/{$id}/attachment"],
            ['storage' => 'cdn', 'object_key' => 'uploads/avatar.png'],
        ]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        $store = $this->createMock(MediaStore::class);
        $store->method('isConfigured')->willReturn(true);
        $store->method('deletePrefix')->willReturnCallback(function (string $prefix) use (&$deleted, $id): void {
            $deleted[] = $prefix;
            if ($prefix === "workspaces/{$id}/") {
                throw new RuntimeException('storage down');
            }
        });
        $files = $this->createMock(FileService::class);
        $files->method('deleteRecordedObject')->willReturnCallback(function (string $storage, string $key) use (&$deleted): void {
            $deleted[] = "{$storage}:{$key}";
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $listener = new PurgeWorkspaceStorage($store, $files, $em, $logger);

        $listener(new WorkspaceDeletingEvent($workspace));
        self::assertSame([], $deleted, 'Nothing goes while the rows are still there.');

        $listener(new WorkspaceDeletedEvent($workspace));
        self::assertSame([
            "media/{$id}/",
            "workspaces/{$id}/",
            "kb/{$id}/",
            "private:conversations/{$id}/attachment",
            'cdn:uploads/avatar.png',
        ], $deleted);
    }
}
