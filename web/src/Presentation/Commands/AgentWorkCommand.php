<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Conversation\Application\AgentAlerts;
use Conversation\Application\ConversationTurns;
use Conversation\Application\ConversationWorks;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Carries the works of the agent that no request carries: those whose process died, those the provider made wait, those
 * of its helpers, those a job that ends or a schedule starts. Kept running by supervisord (docker/supervisord.conf).
 *
 * With --watch it carries none, so that it is never busy: it starts what is due, picks up what a dead process left, and
 * tells the creators who are away what came of their works.
 *
 * One work per process, with its helpers, then it starts afresh: its memory, its entity manager and the credits it was
 * let through with never pass from one company to another.
 */
#[AsCommand(name: 'agent:work', description: 'Carries the works of the agent that wait for a process.')]
final class AgentWorkCommand extends Command
{
    /** Seconds without a work before the process gives way to a new one. */
    private const LIFE = 60;

    /** Seconds between two looks at the conversations opened from another one: each looks at its productions. */
    private const OPENED_EVERY = 10;

    public function __construct(private ConversationTurns $turns, private ConversationWorks $works, private AgentAlerts $alerts)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('watch', description: 'Looks after the works and the hours of the agent, and carries nothing.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        for ($end = time() + self::LIFE; time() < $end; sleep(1)) {
            if ($input->getOption('watch')) {
                $this->watch();
                continue;
            }
            $work = $this->works->due();
            if ($work !== null) {
                $output->writeln('Work ' . $work);
                $this->turns->work($work);
                break;
            }
        }

        return Command::SUCCESS;
    }

    private function watch(): void
    {
        $this->turns->sweepClicks();
        $this->turns->sweepHelpers();
        $this->turns->sweepSchedules($this->alerts->remind(...));
        if (time() % self::OPENED_EVERY === 0) {
            $this->turns->sweepOpened();
        }
        $this->alerts->sweep();
    }
}
