<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/sources')]
abstract class ProgressionSourcesApi extends ProgressionApi
{
}
