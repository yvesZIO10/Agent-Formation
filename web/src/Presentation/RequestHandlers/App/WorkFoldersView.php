<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\App;

use Easy\Http\Message\RequestMethod;
use Easy\Router\Attributes\Route;
use Presentation\AccessControls\Permission;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\Response\ViewResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Route(path: '/work-folders', method: RequestMethod::GET)]
class WorkFoldersView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request);

        return new ViewResponse('/templates/app/work-folders.twig');
    }
}
