<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Shared\Infrastructure\Audit\SecurityAuditTrail;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'app:security:verify-audit-log')]
final class VerifySecurityAuditCommand extends Command
{
    public function __construct(private SecurityAuditTrail $audit)
    {
        parent::__construct();
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        try {
            $count = $this->audit->verify();
        } catch (Throwable) {
            $output->writeln(
                'Security audit verification failed; no event data was emitted.'
            );

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            'Security audit chain verified: entries=%d.',
            $count,
        ));

        return Command::SUCCESS;
    }
}
