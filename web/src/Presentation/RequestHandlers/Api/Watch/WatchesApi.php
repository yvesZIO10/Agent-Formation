<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/watches')]
abstract class WatchesApi extends Api
{
    use AuthorizesWatchResources;
    use PaginatesWatchLists;
}
