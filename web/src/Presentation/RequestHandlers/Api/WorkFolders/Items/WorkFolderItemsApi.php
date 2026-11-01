<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Items;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;

#[Path('/work-folders/[uuid:folder_id]/items')]
abstract class WorkFolderItemsApi extends Api
{
    use AuthorizesWorkFolderAccess;
    use FindsWorkFolder;
}
