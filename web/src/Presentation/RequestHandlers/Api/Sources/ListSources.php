<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Dataset\Application\Commands\ListDataUnitsCommand;
use Dataset\Domain\Entities\AbstractDataUnitEntity;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Entities\LinkUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Dataset\Domain\ValueObjects\Type;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\Resources\Api\FileUnitResource;
use Presentation\Resources\Api\LinkUnitResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Dataset\Domain\ValueObjects\SortParameter;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\MaxResults;
use Shared\Domain\ValueObjects\SortDirection;

#[Route(path: '/', method: RequestMethod::GET)]
class ListSources extends SourcesApi implements RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        /** @var UserEntity */
        $user = $request->getAttribute(UserEntity::class);
        /** @var WorkspaceEntity */
        $workspace = $request->getAttribute(WorkspaceEntity::class);

        $params = (object) $request->getQueryParams();

        $cmd = new ListDataUnitsCommand();
        $cmd->user = $user;
        $cmd->workspace = $workspace;

        if (property_exists($params, 'type')) {
            $type = $params->type;
            match ($type) {
                'file' => $cmd->type = Type::FILE,
                'link' => $cmd->type = Type::LINK,
                default => throw new ValidationException(
                    'Invalid source type',
                    'type'
                ),
            };
        }

        if (property_exists($params, 'query')) {
            if (!is_string($params->query)) {
                throw new ValidationException('Invalid query', 'query');
            }
            $cmd->query = $params->query;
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
        if ($cursor && (!is_string($cursor) || !Uuid::isValid($cursor))) {
            throw new ValidationException(
                'Invalid cursor',
                $startingAfter ? 'starting_after' : 'ending_before'
            );
        }

        if ($startingAfter) {
            $cmd->setCursor(
                $startingAfter,
                'starting_after'
            );
        } elseif ($endingBefore) {
            $cmd->setCursor(
                $endingBefore,
                'ending_before'
            );
        }

        if (property_exists($params, 'limit')) {
            $limit = filter_var($params->limit, FILTER_VALIDATE_INT);
            if ($limit === false || $limit < 1 || $limit > MaxResults::MAX) {
                throw new ValidationException('Invalid limit', 'limit');
            }
            $cmd->setLimit($limit);
        }

        try {
            /** @var Iterator<int,AbstractDataUnitEntity> $items */
            $items = $this->dispatcher->dispatch($cmd);
        } catch (DataUnitNotFoundException $th) {
            throw new ValidationException(
                'Invalid cursor',
                property_exists($params, 'starting_after')
                    ? 'starting_after'
                    : 'ending_before',
                previous: $th
            );
        }

        $res = new ListResource();
        foreach ($items as $item) {
            match (true) {
                $item instanceof FileUnitEntity =>
                $res->pushData(new FileUnitResource($item)),

                $item instanceof LinkUnitEntity =>
                $res->pushData(new LinkUnitResource($item)),

                default => null,
            };
        }

        return new JsonResponse($res);
    }
}
