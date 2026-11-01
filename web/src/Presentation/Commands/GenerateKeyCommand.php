<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Easy\Container\Attributes\Inject;
use Easy\Menv\Env;
use Override;
use Shared\Infrastructure\Crypto\KeyProvider;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Writes an APP_ENCRYPTION_KEY into .env.
 *
 * New installations get one from the installer. This exists for installations
 * that predate encryption, and is deliberately awkward to run twice: replacing
 * a key that is already in use makes every value encrypted under it
 * permanently unreadable.
 */
#[AsCommand(name: 'app:generate-key')]
class GenerateKeyCommand extends Command
{
    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->setDescription(
                'Generate the encryption key used for stored credentials'
            )
            ->addOption(
                'force',
                null,
                InputOption::VALUE_NONE,
                'Replace an existing key. Everything encrypted with the old '
                    . 'key becomes unreadable.'
            );
    }

    #[Override]
    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        $path = $this->rootDir . '/.env';

        if (!file_exists($path)) {
            $io->error(
                'No .env file found at ' . $path . '. Install the application '
                    . 'first.'
            );

            return Command::FAILURE;
        }

        $existing = env(KeyProvider::ENV_NAME);
        $hasExisting = is_string($existing) && trim($existing) !== '';

        if ($hasExisting && !$input->getOption('force')) {
            $io->warning(sprintf(
                '%s is already set. Leaving it alone.',
                KeyProvider::ENV_NAME
            ));

            $io->text([
                'Replacing it would make every credential encrypted with the',
                'old key permanently unreadable -- every connected service',
                'would have to be set up again.',
                '',
                'Re-run with --force only if you accept that.',
            ]);

            return Command::SUCCESS;
        }

        if ($hasExisting) {
            $io->warning('Replacing the existing key.');

            if (!$io->confirm('Are you sure?', false)) {
                $io->text('Nothing was changed.');

                return Command::SUCCESS;
            }
        }

        try {
            (new Env($path))
                ->set(KeyProvider::ENV_NAME, KeyProvider::generate())
                ->save();
        } catch (Throwable $th) {
            $io->error('Could not write .env: ' . $th->getMessage());

            return Command::FAILURE;
        }

        $io->success(KeyProvider::ENV_NAME . ' written to .env.');
        $io->text([
            'Back this key up together with your database.',
            'Without it, stored credentials cannot be read back.',
        ]);

        return Command::SUCCESS;
    }
}
