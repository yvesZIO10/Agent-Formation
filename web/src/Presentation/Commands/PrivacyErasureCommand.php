<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use User\Application\Privacy\PrivacyErasureOrchestratorInterface;
use User\Domain\Repositories\UserRepositoryInterface;

#[AsCommand(name: 'app:privacy:erasure')]
final class PrivacyErasureCommand extends Command
{
    public function __construct(
        private PrivacyErasureOrchestratorInterface $orchestrator,
        private UserRepositoryInterface $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'user-id',
                null,
                InputOption::VALUE_REQUIRED,
                'Subject UUID. Never printed by this command.'
            )
            ->addOption(
                'dry-run',
                null,
                InputOption::VALUE_NONE,
                'Inventory categories and counts without persisting a job.'
            )
            ->addOption(
                'request',
                null,
                InputOption::VALUE_NONE,
                'Create an idempotent request for --user-id.'
            )
            ->addOption(
                'receipt',
                null,
                InputOption::VALUE_REQUIRED,
                'Resume a random erasure receipt identifier.'
            )
            ->addOption(
                'steps',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum steps for one receipt (1-20).',
                '1'
            )
            ->addOption(
                'limit',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum queued requests processed once (1-100).',
                '10'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $userId = trim((string) $input->getOption('user-id'));
        $receiptId = trim((string) $input->getOption('receipt'));

        if ((bool) $input->getOption('dry-run')) {
            if (!Uuid::isValid($userId)) {
                $output->writeln('A valid --user-id is required for dry-run.');
                return Command::INVALID;
            }
            $preview = $this->orchestrator->preview(
                $this->users->ofId(new Id($userId))
            );
            $output->writeln((string) json_encode(
                $preview,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT
            ));
            return Command::SUCCESS;
        }

        if ((bool) $input->getOption('request')) {
            if (!Uuid::isValid($userId)) {
                $output->writeln('A valid --user-id is required for request.');
                return Command::INVALID;
            }
            $receipt = $this->orchestrator->request(
                $this->users->ofId(new Id($userId)),
                actorType: 'system',
            );
            $output->writeln((string) json_encode(
                $receipt,
                JSON_THROW_ON_ERROR
            ));
            return Command::SUCCESS;
        }

        if ($receiptId !== '') {
            if (!Uuid::isValid($receiptId)) {
                $output->writeln('A valid --receipt is required.');
                return Command::INVALID;
            }
            $steps = max(1, min(20, (int) $input->getOption('steps')));
            $receipt = null;
            for ($index = 0; $index < $steps; $index++) {
                $receipt = $this->orchestrator->process($receiptId);
                if (
                    $receipt->status->value === 'completed'
                    || str_starts_with($receipt->status->value, 'blocked')
                    || $receipt->status->value === 'legal_hold'
                ) {
                    break;
                }
            }
            $output->writeln((string) json_encode(
                $receipt,
                JSON_THROW_ON_ERROR
            ));
            return Command::SUCCESS;
        }

        $limit = max(1, min(100, (int) $input->getOption('limit')));
        foreach ($this->orchestrator->processPending($limit) as $receipt) {
            $output->writeln((string) json_encode(
                $receipt,
                JSON_THROW_ON_ERROR
            ));
        }
        return Command::SUCCESS;
    }
}
