<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\AlertRecipients;

use AgentWork\Infrastructure\Persistence\MissionStore;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Domain\ValueObjects\Id;
use Throwable;
use User\Domain\Entities\UserEntity;
use Watch\Domain\Repositories\WatchRepositoryInterface;
use Workspace\Domain\Entities\WorkspaceEntity;

/**
 * « Stop receiving these alerts » (trou n°9): the person leaves a routine's or a watch's list themselves.
 * Only themselves; the creator sees it and cannot add them back over it.
 */
#[Route(path: '/stop', method: RequestMethod::POST)]
final class StopAlertsRequestHandler extends AlertRecipientsApi implements RequestHandlerInterface
{
    public function __construct(
        private MissionStore $store,
        private WatchRepositoryInterface $watches,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var WorkspaceEntity $workspace */
        $workspace = $request->getAttribute(WorkspaceEntity::class);
        $userId = (string) $request->getAttribute(UserEntity::class)->getId();
        $body = (array) $request->getParsedBody();
        $name = isset($body['routine'])
            ? $this->stopRoutine((string) $body['routine'], (string) $workspace->getId(), $userId)
            : $this->stopWatch((string) ($body['watch'] ?? ''), $workspace, $userId);

        return new JsonResponse(['name' => $name]);
    }

    private function stopRoutine(string $routineId, string $workspaceId, string $userId): string
    {
        try {
            $routine = $this->store->get($routineId, $workspaceId);
        } catch (Throwable $error) {
            throw new NotFoundException(param: 'routine', previous: $error);
        }
        if ($routine['kind'] !== 'trigger') {
            throw new NotFoundException(param: 'routine');
        }
        $routine['payload']['muted'] = array_values(array_unique([...($routine['payload']['muted'] ?? []), $userId]));
        $this->store->save($routine);

        return (string) ($routine['payload']['label'] ?? '');
    }

    private function stopWatch(string $watchId, WorkspaceEntity $workspace, string $userId): string
    {
        try {
            $watch = $this->watches->find(new Id($watchId));
        } catch (Throwable $error) {
            throw new NotFoundException(param: 'watch', previous: $error);
        }
        if ($watch === null || !$watch->getWorkspace()->getId()->equals($workspace->getId())) {
            throw new NotFoundException(param: 'watch');
        }
        $watch->muteRecipient($userId);
        $this->watches->flush();

        return $watch->getName();
    }
}
