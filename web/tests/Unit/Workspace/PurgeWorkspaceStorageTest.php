<?php

declare(strict_types=1);

namespace Tests\Unit\Workspace;

use Agent\Infrastructure\ClaudeRelay;
use Agent\Infrastructure\MediaStore;
use Assistant\Infrastructure\Qdrant;
use Assistant\Infrastructure\WorkspaceQdrant;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Laminas\Diactoros\RequestFactory;
use Laminas\Diactoros\Response\JsonResponse;
use Laminas\Diactoros\StreamFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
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
        $connection->expects(self::once())->method('fetchFirstColumn')->willReturn(['file_given0001']);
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
        // Qdrant answers that each collection exists, and records each deletion of points.
        $http = $this->createMock(ClientInterface::class);
        $http->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use (&$deleted): JsonResponse {
            if (str_contains($request->getUri()->getPath(), '/points/delete')) {
                $body = json_decode((string) $request->getBody(), true);
                $deleted[] = explode('/', $request->getUri()->getPath())[2] . ':' . $body['filter']['must'][0]['match']['value'];
            }

            return new JsonResponse(['result' => ['exists' => true]]);
        });
        $courseIndex = new Qdrant($http, new RequestFactory(), new StreamFactory(), 'http://qdrant:6333', '', 'knowledge');
        $knowledgeIndex = new WorkspaceQdrant($http, new RequestFactory(), new StreamFactory(), 'http://qdrant:6333', '', 'workspace_knowledge');
        $relay = $this->createMock(ClaudeRelay::class);
        $relay->method('deleteFile')->willReturnCallback(function (string $file) use (&$deleted): void {
            $deleted[] = $file;
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $listener = new PurgeWorkspaceStorage($store, $files, $courseIndex, $knowledgeIndex, $relay, $em, $logger);

        $listener(new WorkspaceDeletingEvent($workspace));
        self::assertSame([], $deleted, 'Nothing goes while the rows are still there.');

        $listener(new WorkspaceDeletedEvent($workspace));
        self::assertSame([
            "media/{$id}/",
            "workspaces/{$id}/",
            "kb/{$id}/",
            "private:conversations/{$id}/attachment",
            'cdn:uploads/avatar.png',
            'file_given0001',
            "knowledge:{$id}",
            "workspace_knowledge:{$id}",
        ], $deleted);
    }
}
