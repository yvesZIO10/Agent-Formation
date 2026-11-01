<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Ai\Infrastructure\Services\Luma\LumaTemporaryInputSweeper;
use Ai\Infrastructure\Services\Luma\LumaSweeperHeartbeat;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'app:security:sweep-luma-inputs')]
final class SweepLumaTemporaryInputsCommand extends Command
{
    public function __construct(
        private LumaTemporaryInputSweeper $sweeper,
        private LumaSweeperHeartbeat $heartbeat,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'execute',
                null,
                InputOption::VALUE_NONE,
                'Delete eligible objects. Omit for a dry run.',
            )
            ->addOption(
                'ttl-hours',
                null,
                InputOption::VALUE_REQUIRED,
                'Delete inputs older than this TTL (1-168 hours).',
                '24',
            )
            ->addOption(
                'max-items',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum deletes per run (1-1000).',
                '200',
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $execute = (bool) $input->getOption('execute');

        try {
            $report = $this->sweeper->sweep(
                $execute,
                (int) $input->getOption('ttl-hours') * 3_600,
                (int) $input->getOption('max-items'),
            );
        } catch (Throwable) {
            $output->writeln(
                'Luma input sweep failed; no object key was emitted.'
            );

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Luma input sweep: mode=%s scanned=%d candidates=%d deleted=%d '
            . 'failed=%d remaining=%s.',
            $execute ? 'execute' : 'dry-run',
            $report->scanned,
            $report->candidates,
            $report->deleted,
            $report->failed,
            $report->remaining ? 'yes' : 'no',
        ));

        if (!$execute) {
            return $report->failed === 0
                ? Command::SUCCESS
                : Command::FAILURE;
        }

        if (
            !$report->isSuccessful()
            || !$this->heartbeat->recordSuccess($report->deleted)
        ) {
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
