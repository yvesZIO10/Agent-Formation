<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:access:purge-trash')]
final class PurgeAccessTrashCommand extends Command
{
    /** @var array<string,string> */
    private const TABLE_TYPES = [
        'library_item' => 'library_item',
        'assistant' => 'assistant',
        'preset' => 'preset',
        'visual_studio_project' => 'visual_studio_project',
        'voice' => 'voice',
        'data_unit' => 'data_unit',
        'client_presentation' => 'client_presentation',
    ];

    public function __construct(
        private Connection $connection,
        private SecurityAuditTrail $audit,
        private ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->connection->transactional(function (): array {
            $counts = [];
            foreach (self::TABLE_TYPES as $table => $type) {
                $ids = $this->connection->fetchFirstColumn(
                    'SELECT id FROM ' . $table . ' WHERE purge_at IS NOT NULL AND purge_at <= CURRENT_TIMESTAMP'
                );
                foreach ($ids as $id) {
                    $this->deleteGrants($type, (string) $id);
                    $this->connection->delete($table, ['id' => $id], ['id' => ParameterType::BINARY]);
                }
                $counts[$type] = count($ids);
            }

            $roots = $this->connection->fetchFirstColumn(
                'SELECT id FROM work_folder WHERE purge_at IS NOT NULL AND purge_at <= CURRENT_TIMESTAMP'
            );
            $purgedFolders = [];
            foreach ($roots as $root) {
                $descendants = $this->connection->fetchFirstColumn(
                    'SELECT descendant_folder_id FROM work_folder_closure '
                    . 'WHERE ancestor_folder_id = :root ORDER BY depth DESC',
                    ['root' => $root],
                    ['root' => ParameterType::BINARY],
                );
                if ($descendants === []) {
                    $descendants = [$root];
                }
                foreach ($descendants as $folderId) {
                    $key = bin2hex((string) $folderId);
                    if (isset($purgedFolders[$key])) {
                        continue;
                    }
                    foreach (
                        [
                        'library_item' => 'library_item',
                        'visual_studio_project' => 'visual_studio_project',
                        'client_presentation' => 'client_presentation',
                        ] as $table => $type
                    ) {
                        $folderColumn = $table === 'client_presentation' ? 'folder_id' : 'work_folder_id';
                        $contained = $this->connection->fetchFirstColumn(
                            'SELECT id FROM ' . $table . ' WHERE ' . $folderColumn . ' = :folder',
                            ['folder' => $folderId],
                            ['folder' => ParameterType::BINARY],
                        );
                        foreach ($contained as $containedId) {
                            $this->deleteGrants($type, (string) $containedId);
                        }
                        $this->connection->executeStatement(
                            'DELETE FROM ' . $table . ' WHERE ' . $folderColumn . ' = :folder',
                            ['folder' => $folderId],
                            ['folder' => ParameterType::BINARY],
                        );
                    }
                    $linkIds = $this->connection->fetchFirstColumn(
                        'SELECT id FROM work_folder_link WHERE folder_id = :folder',
                        ['folder' => $folderId],
                        ['folder' => ParameterType::BINARY],
                    );
                    foreach ($linkIds as $linkId) {
                        $this->connection->delete('resource_access_grant', [
                            'origin_key' => 'work_folder_link:' . $this->uuid((string) $linkId),
                        ]);
                    }
                    $this->deleteGrants('work_folder', (string) $folderId);
                    $this->connection->delete('work_folder', ['id' => $folderId], ['id' => ParameterType::BINARY]);
                    $purgedFolders[$key] = true;
                }
            }
            $counts['work_folder'] = count($purgedFolders);

            return $counts;
        });

        $total = array_sum($counts);
        $this->audit->recordBestEffort(
            'access.trash_auto_purge',
            'success',
            'system',
            null,
            'trash',
            null,
            null,
            ['resources' => $total, 'folders' => $counts['work_folder'] ?? 0],
        );
        $this->logger?->info('access_trash_purge_total', [
            'metric' => 'access_trash_purge_total',
            'resources' => $total,
            'folders' => $counts['work_folder'] ?? 0,
        ]);
        foreach ($counts as $type => $count) {
            $output->writeln(sprintf('%s: %d', $type, $count));
        }
        $output->writeln(sprintf('<info>Purged %d resource(s).</info>', $total));

        return Command::SUCCESS;
    }

    private function deleteGrants(string $type, string $id): void
    {
        $this->connection->executeStatement(
            'DELETE FROM resource_access_grant WHERE resource_type = :type AND resource_id = :id',
            ['type' => $type, 'id' => $id],
            ['type' => ParameterType::STRING, 'id' => ParameterType::BINARY],
        );
    }

    private function uuid(string $bytes): string
    {
        $hex = bin2hex($bytes);
        return substr($hex, 0, 8) . '-' . substr($hex, 8, 4) . '-' . substr($hex, 12, 4)
            . '-' . substr($hex, 16, 4) . '-' . substr($hex, 20, 12);
    }
}
