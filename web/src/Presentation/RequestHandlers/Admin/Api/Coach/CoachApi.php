<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\Coach;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;

#[Path('/coach')]
abstract class CoachApi extends AdminApi
{
}
