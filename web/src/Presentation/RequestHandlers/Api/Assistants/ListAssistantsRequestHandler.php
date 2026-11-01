<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Assistants;

use Assistant\Application\Commands\ListAssistantsCommand;
use Assistant\Domain\Entities\AssistantEntity;
use Assistant\Domain\Exceptions\AssistantNotFoundException;
use Assistant\Domain\Scope;
use Assistant\Domain\ValueObjects\Status;
use Easy\Http\Message\RequestMethod;
use Easy\Http\Message\StatusCode;
use Easy\Router\Attributes\Route;
use Override;
use Presentation\Exceptions\HttpException;
use Presentation\Resources\Api\AssistantResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Presentation\Validation\ValidatesUuidInput;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use Shared\Infrastructure\CommandBus\Exception\NoHandlerFoundException;
use Traversable;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Assistant\Domain\ValueObjects\SortParameter;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;

#[Route(path: '/', method: RequestMethod::GET)]
class ListAssistantsRequestHandler extends AssistantApi implements
    RequestHandlerInterface
{
    use ValidatesUuidInput;

    public function __construct(
        private Dispatcher $dispatcher,
    ) {
    }

    /**
     * @throws ValidationException
     * @throws NoHandlerFoundException
     */
    #[Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $ws = $request->getAttribute(WorkspaceEntity::class);

        $params = (object) $request->getQueryParams();

        if (property_exists($params, 'group')) {
            return $this->getGroupedAssistants(
                $user,
                $ws,
                $params
            );
        }

        $cmd = new ListAssistantsCommand();
        $cmd->status = Status::ACTIVE;
        $cmd->user = $user;
        $cmd->workspace = $ws;

        $config = $ws->getSubscription()?->getPlan()->getConfig();
        if (
            $config
            && $config->assistants !== null
            && !isset($params->all)
            && !property_exists($params, 'owner')
        ) {
            $cmd->setIds(...$config->assistants);
        }

        if (property_exists($params, 'owner')) {
            if ($params->owner === 'workspace') {
                if (!$ws->getOwner()->getId()->equals($user->getId())) {
                    throw new HttpException(statusCode: StatusCode::FORBIDDEN);
                }

                $cmd->scope = null;
                $cmd->workspace = $ws;
                $cmd->user = null;
            } elseif ($params->owner === 'me') {
                $cmd->scope = null;
                $cmd->user = $user;
                $cmd->workspace = $ws;
            } elseif (!in_array($params->owner, ['me', 'workspace'], true)) {
                throw new ValidationException('Invalid owner', 'owner');
            }
        }

        if (property_exists($params, 'query') && $params->query) {
            if (!is_string($params->query)) {
                throw new ValidationException('Invalid query', 'query');
            }
            $cmd->query = $params->query;
        }

        $this->applyListParameters($cmd, $params);

        try {
            /** @var Traversable<int,AssistantEntity> $assistants */
            $assistants = $this->dispatcher->dispatch($cmd);
        } catch (AssistantNotFoundException $th) {
            throw new ValidationException(
                'Invalid cursor',
                property_exists($params, 'starting_after')
                    ? 'starting_after'
                    : 'ending_before',
                previous: $th
            );
        }

        $res = new ListResource();
        foreach ($assistants as $assistant) {
            $r = new AssistantResource(
                $assistant,
                subscription: $ws->getSubscription()
            );
            $res->pushData($r);
        }

        return new JsonResponse($res);
    }

    private function getGroupedAssistants(
        UserEntity $user,
        WorkspaceEntity $ws,
        object $params
    ): ResponseInterface {
        $base = new ListAssistantsCommand();
        $base->status = Status::ACTIVE;
        $base->user = $user;
        $base->workspace = $ws;

        if (property_exists($params, 'query') && $params->query) {
            if (!is_string($params->query)) {
                throw new ValidationException('Invalid query', 'query');
            }
            $base->query = $params->query;
        }

        $this->applyListParameters($base, $params);

        $data = [];
        $scopes = [Scope::PRIVATE, Scope::TEAM, Scope::COMMUNITY, Scope::SYSTEM];
        $subscription = $ws->getSubscription();

        if (property_exists($params, 'scope')) {
            match ($params->scope) {
                'private' => $scopes = [Scope::PRIVATE],
                'team' => $scopes = [Scope::TEAM],
                'community' => $scopes = [Scope::COMMUNITY],
                'system' => $scopes = [Scope::SYSTEM],
                default => throw new ValidationException(
                    'Invalid scope',
                    'scope'
                ),
            };
        }

        foreach ($scopes as $scope) {
            $cmd = clone $base;
            $cmd->scope = $scope;

            try {
                /** @var Traversable<int,AssistantEntity> $assistants */
                $assistants = $this->dispatcher->dispatch($cmd);
                $groupData = [];
                foreach ($assistants as $assistant) {
                    $groupData[] = new AssistantResource(
                        $assistant,
                        subscription: $subscription
                    );
                }
                $data[$scope->value] = $groupData;
            } catch (AssistantNotFoundException $th) {
                $data[$scope->value] = [];
            }
        }

        return new JsonResponse(new ListResource($data));
    }

    private function applyListParameters(
        ListAssistantsCommand $cmd,
        object $params
    ): void {
        if (property_exists($params, 'category') && $params->category) {
            if (!$this->isValidUuidInput($params->category)) {
                throw new ValidationException('Invalid category', 'category');
            }

            $cmd->setCategory($params->category);
        }

        if (property_exists($params, 'sort') && $params->sort) {
            if (!is_string($params->sort)) {
                throw new ValidationException('Invalid sort', 'sort');
            }

            $sort = explode(':', $params->sort);
            $orderBy = $sort[0] ?? '';
            $dir = strtoupper($sort[1] ?? 'ASC');

            if (
                count($sort) > 2
                || !in_array($orderBy, array_column(SortParameter::cases(), 'value'), true)
                || !in_array($dir, array_column(SortDirection::cases(), 'value'), true)
            ) {
                throw new ValidationException('Invalid sort', 'sort');
            }

            $cmd->setOrderBy($orderBy, $dir);
        }

        $startingAfter = property_exists($params, 'starting_after')
            ? $params->starting_after : null;
        $endingBefore = property_exists($params, 'ending_before')
            ? $params->ending_before : null;

        if ($startingAfter && $endingBefore) {
            throw new ValidationException(
                'Only one cursor may be provided',
                'starting_after'
            );
        }

        $cursor = $startingAfter ?: $endingBefore;
        if ($cursor) {
            if (!$this->isValidUuidInput($cursor)) {
                throw new ValidationException('Invalid cursor', $startingAfter
                    ? 'starting_after' : 'ending_before');
            }

            $cmd->setCursor(
                $cursor,
                $startingAfter ? 'starting_after' : 'ending_before'
            );
        }

        if (property_exists($params, 'limit')) {
            $limit = filter_var($params->limit, FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > MaxResults::MAX) {
                throw new ValidationException('Invalid limit', 'limit');
            }

            $cmd->setLimit($limit);
        }
    }
}
