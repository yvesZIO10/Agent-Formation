<?php

declare(strict_types=1);

namespace Workspace\Application\CommandHandlers;

use Easy\Container\Attributes\Inject;
use Exception;
use Psr\EventDispatcher\EventDispatcherInterface;
use User\Domain\Exceptions\OwnedWorkspaceCapException;
use User\Domain\Repositories\UserRepositoryInterface;
use Workspace\Application\Commands\UpdateWorkspaceCommand;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\Events\WorkspaceUpdatedEvent;
use Workspace\Domain\Exceptions\WorkspaceNotFoundException;
use Workspace\Domain\Exceptions\WorkspaceUserNotFoundException;
use Workspace\Domain\Repositories\WorkspaceRepositoryInterface;
use Workspace\Domain\ValueObjects\ApiKey;
use Workspace\Domain\ValueObjects\ApiKeyChange;
use Workspace\Domain\ValueObjects\ByokProvider;
use Workspace\Infrastructure\Security\ByokSecretCipher;

class UpdateWorkspaceCommandHandler
{
    public function __construct(
        private WorkspaceRepositoryInterface $repo,
        private UserRepositoryInterface $userRepo,
        private EventDispatcherInterface $dispatcher,
        private ByokSecretCipher $byokCipher,
        #[Inject('option.site.workspace_cap')]
        private null|string|int $workspaceCap = null,
    ) {
    }

    /**
     * @throws WorkspaceNotFoundException
     * @throws WorkspaceUserNotFoundException
     * @throws Exception
     */
    public function handle(UpdateWorkspaceCommand $cmd): WorkspaceEntity
    {
        $ws = $this->repo->ofId($cmd->id);

        if ($cmd->name) {
            $ws->setName($cmd->name);
        }

        if ($cmd->ownerId) {
            $user = $this->userRepo->ofId($cmd->ownerId);

            $cap = $user->getWorkspaceCap()->value;

            if ($cap === 0) {
                $cap = $this->workspaceCap;

                if (is_string($cap) && $cap == '') {
                    $cap = null;
                }
            }

            if (
                $cap !== null
                && iterator_count($user->getOwnedWorkspaces()) >= $cap
            ) {
                throw new OwnedWorkspaceCapException();
            }

            $ws->setOwner($user);
        }

        if ($cmd->address) {
            $ws->setAddress($cmd->address);
        }

        if ($cmd->teamLabels !== null) {
            $ws->setTeamLabels($cmd->teamLabels['singular'], $cmd->teamLabels['plural']);
        }

        if ($cmd->openaiApiKeyChange) {
            $ws->setOpenaiApiKey($this->applyKeyChange(
                $ws,
                ByokProvider::OpenAI,
                $cmd->openaiApiKeyChange,
            ));
        }

        if ($cmd->anthropicApiKeyChange) {
            $ws->setAnthropicApiKey($this->applyKeyChange(
                $ws,
                ByokProvider::Anthropic,
                $cmd->anthropicApiKeyChange,
            ));
        }

        if ($cmd->creditCount) {
            $ws->setCreditCount($cmd->creditCount);
        }

        if ($cmd->kind) {
            $ws->classifyAs($cmd->kind);
        }

        // Dispatch the workspace updated event
        $event = new WorkspaceUpdatedEvent($ws);
        $this->dispatcher->dispatch($event);

        return $ws;
    }

    private function applyKeyChange(
        WorkspaceEntity $workspace,
        ByokProvider $provider,
        ApiKeyChange $change,
    ): ApiKey {
        if ($change->isDelete()) {
            return new ApiKey();
        }

        return $this->byokCipher->encrypt(
            (string) $workspace->getId(),
            $provider,
            $change->secret(),
        );
    }
}
