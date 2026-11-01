<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/work-folders')]
abstract class WorkFoldersApi extends Api
{
    use AuthorizesWorkFolderAccess;
}
