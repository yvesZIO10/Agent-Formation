<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Processes;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;

/** The workspace's processes and their runs (trou n°13). */
#[Path('/processes')]
abstract class ProcessesApi extends Api
{
    use AuthorizesWorkFolderAccess;
}
