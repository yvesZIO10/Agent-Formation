<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Works;

use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;
use Presentation\RequestHandlers\Api\WorkFolders\FindsWorkFolder;

abstract class WorkFolderWorksApi extends Api
{
    use AuthorizesWorkFolderAccess;
    use FindsWorkFolder;
}
