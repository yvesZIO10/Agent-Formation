<?php

declare(strict_types=1);

namespace Presentation\Commands;

use InvalidArgumentException;
use Preset\Infrastructure\Services\SeedImporter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Imports the data the app ships with.
 *
 * `app:import:presets` remains as an alias: it is what the installer and any
 * existing deployment script calls.
 */
#[AsCommand(
    name: 'app:import:seeds',
    aliases: ['app:import:presets'],
    description: 'Import the templates and categories shipped with the app'
)]
class ImportSeedsCommand extends Command
{
    public function __construct(
        private SeedImporter $importer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'set',
            's',
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'Which set to import; repeatable. Defaults to all of them.'
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $requested = $input->getOption('set');
        $available = $this->importer->keys();

        // Manifest order, not argument order: presets reference categories by
        // id, so the categories have to land first.
        $keys = $requested
            ? array_values(array_intersect($available, $requested))
            : $available;

        $unknown = array_diff($requested, $available);

        if ($unknown) {
            $output->writeln(sprintf(
                '<error>Unknown set(s): %s</error>',
                implode(', ', $unknown)
            ));
            $output->writeln('Available: ' . implode(', ', $available));

            return Command::INVALID;
        }

        foreach ($keys as $key) {
            $output->writeln(sprintf('Importing <options=bold>%s</>...', $key));

            try {
                $result = $this->importer->import($key);
            } catch (InvalidArgumentException $th) {
                $output->writeln('<error>' . $th->getMessage() . '</error>');

                return Command::FAILURE;
            }

            $output->writeln(sprintf(
                '  <info>%d created</info>, %d updated%s%s%s',
                $result['created'],
                $result['updated'],
                $result['skipped']
                    ? sprintf(', %d already present', $result['skipped'])
                    : '',
                $result['unavailable']
                    ? sprintf(', %d not available', $result['unavailable'])
                    : '',
                $result['failed']
                    ? sprintf(', <error>%d failed</error>', $result['failed'])
                    : ''
            ));

            if ($result['error']) {
                $output->writeln('  <error>' . $result['error'] . '</error>');
            }
        }

        return Command::SUCCESS;
    }
}
