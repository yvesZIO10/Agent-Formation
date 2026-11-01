<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Connectors;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/connectors')]
abstract class ConnectorsApi extends Api
{
}
