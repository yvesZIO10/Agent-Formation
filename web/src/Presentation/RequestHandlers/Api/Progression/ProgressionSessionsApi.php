<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/sessions')]
abstract class ProgressionSessionsApi extends ProgressionApi
{
    use FindsCoachSession;
}
