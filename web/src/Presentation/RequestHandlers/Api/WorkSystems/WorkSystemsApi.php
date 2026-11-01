<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkSystems;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;

#[Path('/work-systems')]
abstract class WorkSystemsApi extends Api
{
    use AuthorizesWorkFolderAccess;
}
