<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Access;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/access')]
abstract class AccessApi extends Api
{
    use ResolvesAccessResource;
}
