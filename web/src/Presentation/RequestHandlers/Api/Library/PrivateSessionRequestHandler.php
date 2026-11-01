<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\CountLibraryItemsCommand;
use Ai\Application\Services\PrivateModeContext;
use Ai\Domain\ValueObjects\State;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * What the current private-mode session holds, for the turn-off prompt.
 *
 * `total` decides whether turning private mode off needs a confirmation at
 * all; `in_flight` whether it has to warn that some generations are still
 * running -- they will finish and be charged, but end up out of reach.
 */
#[Route(path: '/private-session', method: RequestMethod::GET)]
class PrivateSessionRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private PrivateModeContext $privateMode,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->privateMode->getSession()) {
            return new JsonResponse([
                'total' => 0,
                'in_flight' => 0,
            ]);
        }

        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);

        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $total = $this->count($user, $workspace);
        $inFlight = $total > 0
            ? $this->count(
                $user,
                $workspace,
                State::DRAFT,
                State::QUEUED,
                State::PROCESSING
            )
            : 0;

        return new JsonResponse([
            'total' => $total,
            'in_flight' => $inFlight,
        ]);
    }

    private function count(
        UserEntity $user,
        WorkspaceEntity $workspace,
        State ...$states
    ): int {
        $cmd = new CountLibraryItemsCommand();
        $cmd->user = $user;
        $cmd->workspace = $workspace;
        $this->privateMode->scope($cmd);

        if ($states) {
            $cmd->setState(...$states);
        }

        return (int) $this->dispatcher->dispatch($cmd);
    }
}
