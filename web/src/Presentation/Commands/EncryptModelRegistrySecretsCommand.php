<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Shared\Infrastructure\Config\ModelRegistryStorageGuard;
use Shared\Infrastructure\Services\ModelRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'app:security:encrypt-model-registry')]
final class EncryptModelRegistrySecretsCommand extends Command
{
    public function __construct(
        private ModelRegistry $registry,
        private ModelRegistryStorageGuard $storageGuard,
    ) {
        parent::__construct();
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        unset($input);

        if (
            !$this->storageGuard->containsSecrets(
                $this->registry->toArray(),
            )
        ) {
            $output->writeln('Model registry contains no configured secrets.');
            return Command::SUCCESS;
        }

        try {
            $this->registry->save();
        } catch (Throwable) {
            $output->writeln(
                'Model registry encryption failed; no secret data was emitted.',
            );
            return Command::FAILURE;
        }

        $output->writeln(
            'Model registry secrets encrypted. Disable legacy read and rotate prior plaintext credentials.',
        );
        return Command::SUCCESS;
    }
}
