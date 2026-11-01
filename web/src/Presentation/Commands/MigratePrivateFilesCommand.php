<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\ORM\EntityManagerInterface;
use File\Infrastructure\PrivateStorageMigrationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:migrate:private-files')]
final class MigratePrivateFilesCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private PrivateStorageMigrationService $migration,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Validate sources, sizes and accessibility without changing files.',
            )
            ->addOption(
                'batch-size',
                null,
                InputOption::VALUE_REQUIRED,
                'Number of records processed per batch (1-1000).',
                '100',
            )
            ->addOption(
                'max-batches',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum batches per run; 0 processes all available batches.',
                '0',
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $dryRun = (bool) $input->getOption('dry-run');
        $batchSize = max(1, min(1000, (int) $input->getOption('batch-size')));
        $maxBatches = max(0, (int) $input->getOption('max-batches'));
        $report = static fn(string $message) => $output->writeln($message);

        $failed = 0;
        $warnings = 0;
        $migrated = 0;
        $uploadCursor = null;
        $batches = 0;

        do {
            $result = $this->migration->migrateUploads(
                $this->em->getConnection(),
                $batchSize,
                $dryRun,
                $uploadCursor,
                $report,
            );
            $migrated += $result['migrated'];
            $failed += $result['failed'];
            $warnings += $result['warnings'];
            $uploadCursor = $result['last_id'];
            $batches++;

            $continue = $result['remaining']
                && ($maxBatches === 0 || $batches < $maxBatches);
        } while ($continue);

        $embeddingCursor = null;
        $embeddingBatches = 0;
        do {
            $embeddingResult = $this->migration->migrateEmbeddings(
                $batchSize,
                $dryRun,
                $embeddingCursor,
                $report,
            );
            $migrated += $embeddingResult['migrated'];
            $failed += $embeddingResult['failed'];
            $warnings += $embeddingResult['warnings'];
            $embeddingCursor = $embeddingResult['last_path'];
            $embeddingBatches++;
            $continue = $embeddingResult['remaining']
                && ($maxBatches === 0 || $embeddingBatches < $maxBatches);
        } while ($continue);

        $output->writeln(sprintf(
            '%s complete: %d checked/migrated, %d failed, %d warnings.',
            $dryRun ? 'Dry-run' : 'Migration',
            $migrated,
            $failed,
            $warnings,
        ));

        return $failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
