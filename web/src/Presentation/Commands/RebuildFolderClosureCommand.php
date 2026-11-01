<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Access\Application\Services\WorkFolderClosureService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Shared\Domain\ValueObjects\Id;

#[AsCommand(name: 'app:access:rebuild-folder-closure')]
final class RebuildFolderClosureCommand extends Command
{
    public function __construct(
        private WorkspaceRepositoryInterface $workspaces,
        private WorkFolderClosureService $closure,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('workspace_id', InputArgument::OPTIONAL, 'Limit the rebuild to one workspace.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = trim((string) ($input->getArgument('workspace_id') ?? ''));
        $workspaces = $id === '' ? $this->workspaces : [$this->workspaces->ofId(new Id($id))];
        $workspaceCount = 0;
        $rowCount = 0;
        foreach ($workspaces as $workspace) {
            if (!$workspace instanceof WorkspaceEntity) {
                continue;
            }
            $rows = $this->closure->rebuildWorkspace($workspace);
            $workspaceCount++;
            $rowCount += $rows;
            $output->writeln(sprintf('<info>%s</info>: %d closure rows', (string) $workspace->getId(), $rows));
        }
        $output->writeln(sprintf('Rebuilt %d workspace(s), %d row(s).', $workspaceCount, $rowCount));

        return Command::SUCCESS;
    }
}
