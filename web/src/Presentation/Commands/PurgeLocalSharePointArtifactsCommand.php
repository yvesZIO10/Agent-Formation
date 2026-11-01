<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Microsoft\Application\Import\PurgeLocalSharePointArtifactsService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:rag:purge-local-sharepoint')]
final class PurgeLocalSharePointArtifactsCommand extends Command
{
    public function __construct(private PurgeLocalSharePointArtifactsService $purge)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Delete the reported derived artifacts.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $apply = (bool) $input->getOption('apply');
        $summary = $this->purge->purge($apply);
        $output->writeln(json_encode([
            'mode' => $apply ? 'apply' : 'dry-run',
            ...$summary,
        ], JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
