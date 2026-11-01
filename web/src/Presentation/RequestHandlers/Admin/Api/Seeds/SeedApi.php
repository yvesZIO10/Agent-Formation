<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Seeds;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;

#[Path('/seeds')]
abstract class SeedApi extends AdminApi {}
