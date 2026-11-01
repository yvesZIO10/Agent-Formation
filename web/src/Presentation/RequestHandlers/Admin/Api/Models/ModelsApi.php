<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Models;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;
use Psr\Http\Server\RequestHandlerInterface;

#[Path('/models')]
abstract class ModelsApi extends AdminApi implements RequestHandlerInterface {}
