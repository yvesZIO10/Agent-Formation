<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Listeners;

use Agent\Infrastructure\ClaudeRelay;
use Agent\Infrastructure\MediaStore;
use Assistant\Infrastructure\Qdrant;
use Assistant\Infrastructure\WorkspaceQdrant;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\FileService;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;
use Workspace\Domain\Events\AbstractWorkspaceEvent;
use Workspace\Domain\Events\WorkspaceDeletingEvent;

/**
 * A deleted company leaves nothing in storage. In the bucket, under its own prefixes: its videos and what was made
 * of them, its course files and logo (media/), its captures, memories and brand kit (workspaces/), its knowledge
 * files (kb/), as MediaPrivacyEraser does for an erased owner. Elsewhere, the files of its conversations and
 * previews: rows of `file` the cascade takes, so read while they are there. And its points in the two search indexes
 * (Qdrant), which hold vectors made from its courses and documents, and the files its threads gave to the provider of
 * the models. Deleted once the rows are gone, so a
 * deletion that fails keeps its media. An object that will not go is logged: storage never stops the deletion.
 */
final class PurgeWorkspaceStorage
{
    /**
     * From one event to the other, by company: static, whatever instance the container gives each event.
     *
     * @var array<string,list<array{storage:string,object_key:string}>>
     */
    private static array $files = [];

    /** @var array<string,list<string>> The copies of its files at the provider of the models, by company. */
    private static array $copies = [];

    public function __construct(
        private MediaStore $store,
        private FileService $fileService,
        private Qdrant $courseIndex,
        private WorkspaceQdrant $knowledgeIndex,
        private ClaudeRelay $relay,
        private EntityManagerInterface $em,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(AbstractWorkspaceEvent $event): void
    {
        $id = (string) $event->workspace->getId();
        if ($event instanceof WorkspaceDeletingEvent) {
            /** @var list<array{storage:string,object_key:string}> $rows */
            $rows = $this->em->getConnection()->fetchAllAssociative(
                'SELECT storage, object_key FROM file WHERE workspace_id = ?',
                [Uuid::fromString($id)->getBytes()],
                [ParameterType::BINARY],
            );
            self::$files[$id] = $rows;
            /** @var list<string> $copies */
            $copies = $this->em->getConnection()->fetchFirstColumn(
                'SELECT provider_file_id FROM conversation_attachment WHERE workspace_id = ? AND provider_file_until > NOW()',
                [Uuid::fromString($id)->getBytes()],
                [ParameterType::BINARY],
            );
            self::$copies[$id] = $copies;

            return;
        }

        if ($this->store->isConfigured()) {
            foreach (["media/{$id}/", "workspaces/{$id}/", "kb/{$id}/"] as $prefix) {
                $this->attempt(fn() => $this->store->deletePrefix($prefix), $id, $prefix);
            }
        }
        foreach (self::$files[$id] ?? [] as $file) {
            $this->attempt(fn() => $this->fileService->deleteRecordedObject($file['storage'], $file['object_key']), $id, $file['object_key']);
        }
        foreach (self::$copies[$id] ?? [] as $copy) {
            $this->attempt(fn() => $this->relay->deleteFile($copy), $id, $copy);
        }
        unset(self::$files[$id], self::$copies[$id]);
        $this->attempt(fn() => $this->courseIndex->forgetWorkspace($id), $id, 'qdrant:knowledge');
        $this->attempt(fn() => $this->knowledgeIndex->forgetWorkspace($id), $id, 'qdrant:workspace_knowledge');
    }

    private function attempt(callable $delete, string $workspace, string $key): void
    {
        try {
            $delete();
        } catch (Throwable $e) {
            $this->logger->error('A deleted workspace left an object in storage', [
                'workspace' => $workspace,
                'key' => $key,
                'exception' => $e,
            ]);
        }
    }
}
