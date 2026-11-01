<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/activities')]
abstract class ProgressionActivitiesApi extends ProgressionApi
{
    use FindsLearningActivity;
}
