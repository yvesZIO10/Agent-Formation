<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WorkFolder\Application\Services\WorkFolderContextIndexService;
use WorkFolder\Domain\Entities\WorkFolderEntity;
use WorkFolder\Domain\Repositories\WorkFolderRepositoryInterface;

#[AsCommand(name: 'app:work-folder:index-context')]
final class IndexWorkFolderContextCommand extends Command
{
    public function __construct(
        private WorkFolderRepositoryInterface $folders,
        private WorkFolderContextIndexService $index,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'folder_id',
            InputArgument::OPTIONAL,
            'Index a single work folder ID. When omitted, all work folders are indexed.'
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $folderId = trim((string) ($input->getArgument('folder_id') ?? ''));
        $folders = [];

        if ($folderId !== '') {
            $folders[] = $this->folders->ofId(new Id($folderId));
        } else {
            foreach ($this->folders as $folder) {
                if ($folder instanceof WorkFolderEntity) {
                    $folders[] = $folder;
                }
            }
        }

        foreach ($folders as $folder) {
            $result = $this->index->ensureIndexed($folder);
            $output->writeln(sprintf(
                '<info>%s</info> %s blocks=%d changed=%d removed=%d errors=%d',
                $folder->getName(),
                $result->status,
                $result->blockCount,
                $result->changedCount,
                $result->removedCount,
                $result->errorCount
            ));
        }

        $output->writeln(sprintf('Indexed %d work folder(s).', count($folders)));

        return Command::SUCCESS;
    }
}
