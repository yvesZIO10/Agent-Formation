<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi;

#[Path('/[uuid:folder_id]/watches')]
abstract class WorkFolderWatchesApi extends WorkFoldersApi
{
    use FindsWorkFolder;
    use PaginatesWatchLists;
}
