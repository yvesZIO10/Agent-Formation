<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Connectors;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;

#[Path('/connectors')]
abstract class ConnectorsApi extends AdminApi
{
}
