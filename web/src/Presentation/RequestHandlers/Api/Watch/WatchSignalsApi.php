<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Watch;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/watch-signals')]
abstract class WatchSignalsApi extends Api
{
    use AuthorizesWatchResources;
}
