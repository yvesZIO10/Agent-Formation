<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Watch;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;

#[Path('/watch')]
abstract class WatchOperationsApi extends AdminApi
{
}
