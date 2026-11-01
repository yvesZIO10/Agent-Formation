<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Tasks;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;

#[Path('/work-folders/[uuid:folder_id]/tasks')]
abstract class WorkFolderTasksApi extends Api
{
    use AuthorizesWorkFolderAccess;
    use FindsWorkFolder;
}
