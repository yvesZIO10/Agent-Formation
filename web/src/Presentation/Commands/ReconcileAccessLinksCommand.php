<?php

declare(strict_types=1);

namespace Presentation\Commands;

use Access\Application\Services\WorkFolderLinkAccessService;
use Access\Domain\ValueObjects\LinkShareMode;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use WorkFolder\Domain\Entities\WorkFolderLinkEntity;
use WorkFolder\Domain\Repositories\WorkFolderLinkRepositoryInterface;

#[AsCommand(name: 'app:access:reconcile-links')]
final class ReconcileAccessLinksCommand extends Command
{
    public function __construct(
        private WorkFolderLinkRepositoryInterface $links,
        private WorkFolderLinkAccessService $access,
        private ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $updated = 0;
        $locked = 0;
        $errors = 0;
        foreach ($this->links as $link) {
            if (!$link instanceof WorkFolderLinkEntity) {
                continue;
            }
            if ($link->getShareMode() === LinkShareMode::LOCKED) {
                $this->access->remove($link);
                $locked++;
                continue;
            }
            $actor = $link->getUser()
                ?? $link->getFolder()->getOwner()
                ?? $link->getFolder()->getWorkspace()->getOwner();
            try {
                $this->access->reconcile($link, $actor);
                $updated++;
            } catch (\Throwable $exception) {
                $errors++;
                $this->logger?->error('access_link_propagation_error_total', [
                    'metric' => 'access_link_propagation_error_total',
                    'link_id' => (string) $link->getId(),
                    'exception' => $exception::class,
                ]);
                $output->writeln(sprintf('<error>%s: %s</error>', (string) $link->getId(), $exception->getMessage()));
            }
        }
        $this->links->flush();
        $output->writeln(sprintf('Reconciled %d, cleaned %d locked, %d error(s).', $updated, $locked, $errors));

        return $errors === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
