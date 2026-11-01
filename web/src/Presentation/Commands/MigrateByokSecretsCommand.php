<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Workspace\Infrastructure\Security\ByokMigrationMode;
use Workspace\Infrastructure\Security\ByokMigrationService;

#[AsCommand(name: 'app:security:migrate-byok')]
final class MigrateByokSecretsCommand extends Command
{
    public function __construct(
        private EntityManagerInterface $em,
        private ByokMigrationService $migration,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'mode',
                null,
                InputOption::VALUE_REQUIRED,
                'One of: dry-run, migrate, verify, rekey.',
                ByokMigrationMode::DryRun->value,
            )
            ->addOption(
                'batch-size',
                null,
                InputOption::VALUE_REQUIRED,
                'Records per transaction (1-500).',
                '100',
            )
            ->addOption(
                'max-batches',
                null,
                InputOption::VALUE_REQUIRED,
                'Hard run bound (1-100 batches).',
                '10',
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $mode = ByokMigrationMode::tryFrom(
            (string) $input->getOption('mode')
        );
        if ($mode === null) {
            $output->writeln('Invalid BYOK operation mode.');
            return Command::INVALID;
        }

        try {
            $report = $this->migration->run(
                $this->em->getConnection(),
                $mode,
                (int) $input->getOption('batch-size'),
                (int) $input->getOption('max-batches'),
            );
        } catch (Throwable) {
            $output->writeln(
                'BYOK operation failed; no secret data was emitted.'
            );
            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'BYOK %s: batches=%d records=%d candidates=%d migrated=%d '
            . 'rekeyed=%d verified=%d plaintext_remaining=%d failed=%d '
            . 'remaining=%s',
            $mode->value,
            $report->batches,
            $report->records,
            $report->candidates,
            $report->migrated,
            $report->rekeyed,
            $report->verified,
            $report->plaintextRemaining,
            $report->failed,
            $report->remaining ? 'yes' : 'no',
        ));

        return $report->isSuccessful($mode)
            ? Command::SUCCESS
            : Command::FAILURE;
    }
}
