<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/goals/[uuid:goal_id]/analytics')]
abstract class ProgressionGoalAnalyticsApi extends ProgressionApi
{
    use FindsLearningGoal;
}
