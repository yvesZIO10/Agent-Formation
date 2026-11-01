<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Microsoft\Infrastructure\Commands\ProcessSharePointImportCommand as ProcessImport;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Runs one explicitly identified SharePoint import without advancing any
 * unrelated scheduled work. Production still uses the central cron runner.
 */
#[AsCommand(name: 'app:microsoft:process-import')]
final class ProcessSharePointImportCommand extends Command
{
    public function __construct(private ProcessImport $process)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('import-id', InputArgument::REQUIRED, 'Avatawork import UUID to process.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $importId = (string) $input->getArgument('import-id');

        try {
            new Id($importId);
        } catch (\Throwable) {
            $output->writeln('<error>Import ID must be a valid UUID.</error>');

            return Command::INVALID;
        }

        ($this->process)($importId);
        $output->writeln(sprintf('SharePoint import %s processed.', $importId));

        return Command::SUCCESS;
    }
}
