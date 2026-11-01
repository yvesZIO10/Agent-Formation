<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Performance;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/performance')]
abstract class PerformanceApi extends Api
{
}
