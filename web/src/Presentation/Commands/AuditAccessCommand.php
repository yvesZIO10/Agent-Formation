<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:access:audit')]
final class AuditAccessCommand extends Command
{
    /** @var array<string,string> */
    private const RESOURCE_TABLES = [
        'work_folder' => 'work_folder',
        'library_item' => 'library_item',
        'assistant' => 'assistant',
        'preset' => 'preset',
        'visual_studio_project' => 'visual_studio_project',
        'voice' => 'voice',
        'source' => 'data_unit',
        'data_unit' => 'data_unit',
        'client_presentation' => 'client_presentation',
    ];

    public function __construct(private Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Run read-only consistency checks.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $schema = $this->connection->createSchemaManager();
        foreach (['resource_access_grant', 'work_folder_closure'] as $required) {
            if (!$schema->tablesExist([$required])) {
                $output->writeln('<error>Missing access table: ' . $required . '</error>');
                return Command::FAILURE;
            }
        }

        $checks = [
            'invalid_grant_values' => (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM resource_access_grant "
                . "WHERE role NOT IN ('viewer','commenter','editor','manager') "
                . "OR principal_type NOT IN ('workspace','user')"
            ),
            'missing_folder_self_closure' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM work_folder f WHERE NOT EXISTS ('
                . 'SELECT 1 FROM work_folder_closure c WHERE c.ancestor_folder_id = f.id '
                . 'AND c.descendant_folder_id = f.id AND c.depth = 0)'
            ),
            'cross_workspace_library_containment' => $this->crossWorkspaceCount(
                'library_item',
                'work_folder_id',
            ),
            'cross_workspace_canvas_containment' => $this->crossWorkspaceCount(
                'visual_studio_project',
                'work_folder_id',
            ),
            'cross_workspace_presentation_containment' => $this->crossWorkspaceCount(
                'client_presentation',
                'folder_id',
            ),
            'migration_issues' => $schema->tablesExist(['access_migration_issue'])
                ? (int) $this->connection->fetchOne('SELECT COUNT(*) FROM access_migration_issue')
                : 0,
        ];

        $orphaned = 0;
        foreach (self::RESOURCE_TABLES as $type => $table) {
            if (!$schema->tablesExist([$table])) {
                continue;
            }
            $orphaned += (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM resource_access_grant grant_row '
                . 'WHERE grant_row.resource_type = ? AND NOT EXISTS ('
                . 'SELECT 1 FROM ' . $table . ' resource WHERE resource.id = grant_row.resource_id)',
                [$type],
            );
        }
        $checks['orphaned_grants'] = $orphaned;

        $critical = 0;
        foreach ($checks as $name => $count) {
            $tag = $count === 0 ? 'info' : 'comment';
            $output->writeln(sprintf('<%s>%s</%s>: %d', $tag, $name, $tag, $count));
            if ($name !== 'migration_issues') {
                $critical += $count;
            }
        }
        $message = $input->getOption('dry-run')
            ? 'Read-only audit completed.'
            : 'Audit completed (no mutations performed).';
        $output->writeln($message);

        return $critical === 0 ? Command::SUCCESS : Command::FAILURE;
    }

    private function crossWorkspaceCount(string $table, string $folderColumn): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM ' . $table . ' resource INNER JOIN work_folder folder '
            . 'ON folder.id = resource.' . $folderColumn . ' '
            . 'WHERE resource.' . $folderColumn . ' IS NOT NULL AND resource.workspace_id <> folder.workspace_id'
        );
    }
}
