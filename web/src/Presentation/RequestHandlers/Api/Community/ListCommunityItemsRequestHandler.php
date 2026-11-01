<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Community;

use Ai\Application\Commands\ListLibraryItemsCommand;
use Ai\Domain\Entities\AbstractLibraryItemEntity;
use Ai\Domain\Entities\ImageEntity;
use Ai\Domain\Entities\VideoEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Ai\Domain\ValueObjects\ItemType;
use Ai\Domain\ValueObjects\State;
use Easy\Container\Attributes\Inject;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Iterator;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ImageResource;
use Presentation\Resources\Api\VideoResource;
use Presentation\Resources\ListResource;
use Presentation\Response\JsonResponse;
use Presentation\Validation\ValidationException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;

/**
 * The community feed: generations their owners chose to publish.
 *
 * Not scoped to a workspace -- that is the point of it. Access rests on
 * Visibility::PUBLIC, which sharing sets alongside the listing flag, so a
 * reader here can also open any item they find (LibraryItemAccessControl).
 */
#[Route(path: '/', method: RequestMethod::GET)]
class ListCommunityItemsRequestHandler extends CommunityApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,

        #[Inject('option.features.community.is_enabled')]
        private bool $isEnabled = false,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!$this->isEnabled) {
            // 404 rather than 403: with sharing switched off, the feed is not
            // a thing this installation has.
            throw new NotFoundException();
        }

        $type = $request->getAttribute('type');
        $params = (object) $request->getQueryParams();

        $cmd = new ListLibraryItemsCommand();
        $cmd->community = true;
        $cmd->type = $type === 'videos' ? ItemType::VIDEO : ItemType::IMAGE;

        // A failed or still-running generation is not something to browse.
        $cmd->setState(State::COMPLETED, State::UNREAD);
        $cmd->setOrderBy('community_shared_at', 'desc');

        if (property_exists($params, 'query') && $params->query) {
            $cmd->query = $params->query;
        }

        if (property_exists($params, 'starting_after') && $params->starting_after) {
            $cmd->setCursor($params->starting_after, 'starting_after');
        }

        if (property_exists($params, 'limit')) {
            $cmd->setLimit((int) $params->limit);
        }

        try {
            /** @var Iterator<int,AbstractLibraryItemEntity> $items */
            $items = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException $th) {
            throw new ValidationException(
                'Invalid cursor',
                'starting_after',
                previous: $th
            );
        }

        $res = new ListResource();
        foreach ($items as $item) {
            match (true) {
                $item instanceof ImageEntity =>
                $res->pushData(new ImageResource($item)),

                $item instanceof VideoEntity =>
                $res->pushData(new VideoResource($item)),

                default => null,
            };
        }

        return new JsonResponse($res);
    }
}
