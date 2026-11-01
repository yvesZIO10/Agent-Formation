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

/** « Processes » (trou n°13): the workspace's processes, drawn as blocks joined by arrows. */
#[Route(path: '/processes', method: RequestMethod::GET)]
class ProcessesView extends AppView implements RequestHandlerInterface
{
    use AuthorizesWorkFolderAccess;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->denyUnlessWorkFolderGranted(Permission::WORK_FOLDER_READ, $request);

        return new ViewResponse('/templates/app/processes.twig');
    }
}
