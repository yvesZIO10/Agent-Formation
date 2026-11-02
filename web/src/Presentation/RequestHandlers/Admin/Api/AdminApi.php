<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api;

use Easy\Router\Attributes\Middleware;
use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\AbstractAdminRequestHandler;

#[Path('/api')]
abstract class AdminApi extends AbstractAdminRequestHandler
{
}
