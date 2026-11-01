<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Library;

use Ai\Application\Commands\ReadLibraryItemCommand;
use Ai\Domain\Entities\ArtifactEntity;
use Ai\Domain\Exceptions\LibraryItemNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\LibraryItemAccessControl;
use Presentation\AccessControls\Permission;
use Presentation\Exceptions\NotFoundException;
use Presentation\Resources\Api\ArtifactResource;
use Presentation\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:id]/versions', method: RequestMethod::GET)]
class ListArtifactVersionsRequestHandler extends LibraryApi implements
    RequestHandlerInterface
{
    public function __construct(
        private LibraryItemAccessControl $ac,
        private Dispatcher $dispatcher,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $cmd = new ReadLibraryItemCommand(
            $request->getAttribute('id'),
        );

        try {
            $item = $this->dispatcher->dispatch($cmd);
        } catch (LibraryItemNotFoundException $th) {
            throw new NotFoundException(
                param: 'id',
                previous: $th
            );
        }

        if (!$item instanceof ArtifactEntity) {
            throw new NotFoundException(param: 'id');
        }

        try {
            $this->ac->denyUnlessGranted(
                Permission::LIBRARY_ITEM_READ,
                $request->getAttribute(UserEntity::class),
                $item
            );
        } catch (NotFoundException) {
            throw new NotFoundException(param: 'id');
        }

        // The artifact itself, with every revision embedded: opening a card
        // written at an older revision then costs one request rather than two,
        // and stepping through the rest costs none.
        return new JsonResponse(new ArtifactResource($item, ['versions']));
    }
}
