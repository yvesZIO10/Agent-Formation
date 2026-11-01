<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/goals')]
abstract class ProgressionGoalsApi extends ProgressionApi
{
    use FindsLearningGoal;
}
