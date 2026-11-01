<?php

declare(strict_types=1);

namespace Presentation\Commands;

use InvalidArgumentException;
use Rag\Application\Services\ManagedRagReconciliationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reconciles only operations that Avatawork has already submitted to its RAG
 * provider.  This is suitable for a scheduler and for the isolated smoke
 * runner; it never discovers or imports SharePoint content.
 */
#[AsCommand(name: 'app:rag:reconcile')]
final class ReconcileManagedRagOperationsCommand extends Command
{
    public function __construct(private readonly ManagedRagReconciliationService $reconciliation)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('watch', null, InputOption::VALUE_NONE, 'Keep reconciling bounded due operations.')
            ->addOption('interval', null, InputOption::VALUE_REQUIRED, 'Watch interval in seconds (1-60).', '10');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $interval = $this->interval($input);
        } catch (InvalidArgumentException) {
            $output->writeln('<error>Invalid RAG reconciliation interval.</error>');

            return Command::INVALID;
        }

        $disabledReported = false;
        if ($input->getOption('watch')) {
            $output->writeln('<info>Managed RAG reconciliation worker started.</info>');
        }
        do {
            if (!$this->reconciliation->isGloballyEnabled()) {
                if (!$disabledReported) {
                    $output->writeln('<comment>Managed RAG reconciliation is disabled for this process.</comment>');
                    $disabledReported = true;
                }
                if (!$input->getOption('watch')) {
                    return Command::SUCCESS;
                }
                sleep($interval);

                continue;
            }
            $disabledReported = false;
            $processed = $this->reconciliation->reconcileAll();
            if ($processed > 0 || !$input->getOption('watch')) {
                $output->writeln(sprintf('Managed RAG operations reconciled: %d.', $processed));
            }
            if (!$input->getOption('watch')) {
                return Command::SUCCESS;
            }
            sleep($interval);
        } while (true);
    }

    private function interval(InputInterface $input): int
    {
        $interval = filter_var($input->getOption('interval'), FILTER_VALIDATE_INT);
        if (!is_int($interval) || $interval < 1 || $interval > 60) {
            throw new InvalidArgumentException('Invalid interval.');
        }

        return $interval;
    }
}
