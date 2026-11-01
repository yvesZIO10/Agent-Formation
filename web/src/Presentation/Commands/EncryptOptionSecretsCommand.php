<?php

declare(strict_types=1);

namespace Presentation\Commands;

use InvalidArgumentException;
use Option\Infrastructure\Security\OptionSecretMigrationMode;
use Option\Infrastructure\Security\OptionSecretMigrationService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'app:security:encrypt-option-secrets')]
final class EncryptOptionSecretsCommand extends Command
{
    public function __construct(
        private OptionSecretMigrationService $migration,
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
                'dry-run',
            )
            ->addOption(
                'after-cursor',
                null,
                InputOption::VALUE_REQUIRED,
                'Opaque cursor returned by the prior bounded window.',
                '',
            )
            ->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum records inspected in this run (1-5000).',
                '5000',
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        try {
            $mode = $this->parseMode($input);
            $afterKey = $this->parseCursor($input);
            $limit = $this->parseInteger($input, 'limit', 1, 5000);
        } catch (InvalidArgumentException) {
            $output->writeln('Invalid option secret migration parameters.');
            return Command::INVALID;
        }

        try {
            $report = $this->migration->run($mode, $afterKey, $limit);
        } catch (Throwable) {
            $output->writeln(
                'Option secret operation failed; no secret data was emitted.',
            );
            return Command::FAILURE;
        }

        $output->writeln($report->summary($mode));
        return $report->isSuccessful($mode)
            ? Command::SUCCESS
            : Command::FAILURE;
    }

    private function parseMode(InputInterface $input): OptionSecretMigrationMode
    {
        return new OptionSecretMigrationMode(
            strtolower(trim((string) $input->getOption('mode'))),
        );
    }

    private function parseInteger(
        InputInterface $input,
        string $name,
        int $minimum,
        int $maximum,
    ): int {
        $value = filter_var(
            $input->getOption($name),
            FILTER_VALIDATE_INT,
        );
        if (
            !is_int($value)
            || $value < $minimum
            || $value > $maximum
        ) {
            throw new InvalidArgumentException('Invalid migration bound.');
        }

        return $value;
    }

    private function parseCursor(InputInterface $input): ?string
    {
        $encoded = trim((string) $input->getOption('after-cursor'));
        if ($encoded === '') {
            return null;
        }

        $decoded = base64_decode($encoded, true);
        if (
            !is_string($decoded)
            || $decoded === ''
            || strlen($decoded) > 255
            || preg_match('/[\x00-\x1F\x7F]/', $decoded) === 1
        ) {
            throw new InvalidArgumentException('Invalid migration cursor.');
        }

        return $decoded;
    }
}
