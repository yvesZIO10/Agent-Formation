<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Billing\Application\Commands\CancelSubscriptionCommand;
use Psr\EventDispatcher\EventDispatcherInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Workspace\Application\Commands\DeleteWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Events\WorkspaceDeletedEvent;
use Workspace\Domain\Events\WorkspaceDeletingEvent;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;

class DeleteWorkspaceCommandHandler
{
    public function __construct(
        private WorkspaceRepositoryInterface $repo,
        private EventDispatcherInterface $dispatcher,
        private Dispatcher $commands,
    ) {
    }

    /**
     * @throws WorkspaceNotFoundException
     */
    public function handle(DeleteWorkspaceCommand $cmd): void
    {
        $ws = $cmd->ws instanceof WorkspaceEntity
            ? $cmd->ws
            : $this->repo->ofId($cmd->ws);

        // Deleting must not leave the payment provider charging: a refusal
        // from the provider stops the deletion here.
        $subscription = $ws->getSubscription();
        if ($subscription !== null) {
            $this->commands->dispatch(new CancelSubscriptionCommand($subscription));
        }

        // External control planes must acknowledge deletion before local provenance is cascaded.
        $this->dispatcher->dispatch(new WorkspaceDeletingEvent($ws));
        $this->repo->remove($ws);
        // The rows are gone when WorkspaceDeletedEvent is heard: its listeners may then purge what lived outside them.
        $this->repo->flush();

        $event = new WorkspaceDeletedEvent($ws);
        $this->dispatcher->dispatch($event);
    }
}
