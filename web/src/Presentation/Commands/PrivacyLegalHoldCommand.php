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
use User\Domain\Repositories\UserRepositoryInterface;
use User\Infrastructure\Privacy\PrivacyLegalHoldService;

#[AsCommand(name: 'app:privacy:legal-hold')]
final class PrivacyLegalHoldCommand extends Command
{
    public function __construct(
        private PrivacyLegalHoldService $holds,
        private UserRepositoryInterface $users,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('action', null, InputOption::VALUE_REQUIRED, 'apply or release')
            ->addOption(
                'user-id',
                null,
                InputOption::VALUE_REQUIRED,
                'Subject UUID. Never printed.'
            )
            ->addOption(
                'actor-id',
                null,
                InputOption::VALUE_REQUIRED,
                'Administrator UUID. Never printed.'
            )
            ->addOption(
                'reason-code',
                null,
                InputOption::VALUE_REQUIRED,
                'Bounded non-PII reason code required for apply.'
            )
            ->addOption(
                'policy-version',
                null,
                InputOption::VALUE_REQUIRED,
                'Approved retention policy version required for apply.'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $action = strtolower(trim((string) $input->getOption('action')));
        $userId = trim((string) $input->getOption('user-id'));
        $actorId = trim((string) $input->getOption('actor-id'));
        if (
            !in_array($action, ['apply', 'release'], true)
            || !Uuid::isValid($userId)
            || !Uuid::isValid($actorId)
        ) {
            $output->writeln(
                'Valid --action, --user-id and --actor-id values are required.'
            );
            return Command::INVALID;
        }

        $subject = $this->users->ofId(new Id($userId));
        $actor = $this->users->ofId(new Id($actorId));
        if ($action === 'apply') {
            $changed = $this->holds->apply(
                $subject,
                $actor,
                (string) $input->getOption('reason-code'),
                (string) $input->getOption('policy-version'),
            );
        } else {
            $changed = $this->holds->release($subject, $actor);
        }

        $result = $action === 'apply' ? 'applied' : 'released';
        $output->writeln('legal_hold=' . ($changed ? $result : 'unchanged'));
        return Command::SUCCESS;
    }
}
