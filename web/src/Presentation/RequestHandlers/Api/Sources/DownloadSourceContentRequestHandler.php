<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Sources;

use Dataset\Application\Commands\ReadDataUnitCommand;
use Dataset\Domain\Entities\FileUnitEntity;
use Dataset\Domain\Exceptions\DataUnitNotFoundException;
use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use File\Infrastructure\FileService;
use Presentation\AccessControls\Permission;
use Presentation\AccessControls\SourceAccessControl;
use Presentation\Exceptions\NotFoundException;
use Presentation\Response\PrivateFileResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Shared\Infrastructure\CommandBus\Dispatcher;
use User\Domain\Entities\UserEntity;

#[Route(path: '/[uuid:sourceId]/content', method: RequestMethod::GET)]
final class DownloadSourceContentRequestHandler extends SourcesApi implements
    RequestHandlerInterface
{
    public function __construct(
        private Dispatcher $dispatcher,
        private SourceAccessControl $access,
        private FileService $files,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $source = $this->dispatcher->dispatch(new ReadDataUnitCommand(
                $request->getAttribute('sourceId')
            ));
        } catch (DataUnitNotFoundException $error) {
            throw new NotFoundException(previous: $error);
        }

        if (!$source instanceof FileUnitEntity) {
            throw new NotFoundException();
        }

        /** @var UserEntity $user */
        $user = $request->getAttribute(UserEntity::class);
        $this->access->denyUnlessGranted(
            Permission::READ,
            $user,
            $source,
        );

        $file = $source->getFile();

        return new PrivateFileResponse(
            $this->files->getFileContents($file),
            basename($file->getObjectKey()->value),
            false,
        );
    }
}
