<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\WorkFolders;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

/** The « Tracking » of a team or a client (trou n°10), beside the folder's own API. */
#[Path('/work-folders')]
abstract class WorkFolderTrackingApi extends Api
{
    use AuthorizesWorkFolderAccess;
}
