<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\WebMonitors;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;
use Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi;

// Meme correction que WebImport : le prefixe du parent ne se repete pas.
#[Path('/[uuid:folder_id]/web-monitors')]
abstract class WorkFolderWebMonitorsApi extends WorkFoldersApi
{
    use AuthorizesWorkFolderAccess;
    use FindsWorkFolder;
}
