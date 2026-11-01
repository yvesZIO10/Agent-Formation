<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Assistants;

use Assistant\Application\Commands\CountAssistantsCommand;
use Assistant\Domain\ValueObjects\Status;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Services\CountResponseFactory;
use Presentation\Validation\ValidationException;
use Presentation\Validation\ValidatesUuidInput;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

#[Route(path: '/count', method: RequestMethod::GET)]
class CountAssistantsRequestHandler extends AssistantApi implements
    RequestHandlerInterface
{
    use ValidatesUuidInput;

    public function __construct(
        private Dispatcher $dispatcher,
        private CountResponseFactory $responses,
    ) {
    }

    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $params = (object) $request->getQueryParams();
        $command = $this->createCommand($user, $workspace);
        $this->applyPlanScope($command, $params, $workspace);
        $this->applyOwnerScope($command, $params, $workspace, $user);
        $this->applyQuery($command, $params);
        $this->applyCategory($command, $params);

        /** @var int */
        $count = $this->dispatcher->dispatch($command);
        return $this->responses->create($count);
    }

    private function createCommand(
        UserEntity $user,
        WorkspaceEntity $workspace,
    ): CountAssistantsCommand {
        $command = new CountAssistantsCommand();
        $command->status = Status::ACTIVE;
        $command->user = $user;
        $command->workspace = $workspace;

        return $command;
    }

    private function applyPlanScope(
        CountAssistantsCommand $command,
        object $params,
        WorkspaceEntity $workspace,
    ): void {
        $config = $workspace->getSubscription()?->getPlan()->getConfig();
        if (
            $config
            && $config->assistants !== null
            && !isset($params->all)
            && !property_exists($params, 'owner')
        ) {
            $command->setIds(...$config->assistants);
        }
    }

    private function applyOwnerScope(
        CountAssistantsCommand $command,
        object $params,
        WorkspaceEntity $workspace,
        UserEntity $user,
    ): void {
        if (!property_exists($params, 'owner')) {
            return;
        }

        if ($params->owner === 'workspace') {
            if (!$workspace->getOwner()->getId()->equals($user->getId())) {
                throw new HttpException(statusCode: StatusCode::FORBIDDEN);
            }

            $command->scope = null;
            $command->workspace = $workspace;
            $command->user = null;
            return;
        }

        if ($params->owner === 'me') {
            $command->scope = null;
            $command->user = $user;
            $command->workspace = $workspace;
            return;
        }

        throw new ValidationException('Invalid owner', 'owner');
    }

    private function applyQuery(
        CountAssistantsCommand $command,
        object $params,
    ): void {
        if (!property_exists($params, 'query') || !$params->query) {
            return;
        }

        if (!is_string($params->query)) {
            throw new ValidationException('Invalid query', 'query');
        }

        $command->query = $params->query;
    }

    private function applyCategory(
        CountAssistantsCommand $command,
        object $params,
    ): void {
        if (!property_exists($params, 'category') || !$params->category) {
            return;
        }

        if (!$this->isValidUuidInput($params->category)) {
            throw new ValidationException('Invalid category', 'category');
        }

        $command->setCategory($params->category);
    }
}
