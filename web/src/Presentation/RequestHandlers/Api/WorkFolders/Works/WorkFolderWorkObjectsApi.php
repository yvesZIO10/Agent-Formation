<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders\Works;

use Presentation\RequestHandlers\Api\Api;
use Presentation\RequestHandlers\Api\WorkFolders\AuthorizesWorkFolderAccess;

abstract class WorkFolderWorkObjectsApi extends Api
{
    use AuthorizesWorkFolderAccess;
}
