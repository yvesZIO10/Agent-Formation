<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Watch\Application\Services\WatchScheduler;

#[AsCommand(name: 'app:watch:schedule')]
final class ScheduleWatchesCommand extends Command
{
    public function __construct(private WatchScheduler $scheduler)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum watches to dispatch.', '1000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, min(1000, (int) $input->getOption('limit')));
        $result = $this->scheduler->dispatchDue($limit);
        $output->writeln(sprintf(
            'Watch scheduling: examined=%d started=%d duplicates=%d failed=%d quota_blocked=%d',
            $result->examined,
            $result->started,
            $result->duplicates,
            $result->failed,
            $result->quotaBlocked,
        ));
        return $result->failed === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
