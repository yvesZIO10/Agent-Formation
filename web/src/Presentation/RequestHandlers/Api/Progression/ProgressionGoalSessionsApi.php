<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/goals/[uuid:goal_id]/sessions')]
abstract class ProgressionGoalSessionsApi extends ProgressionApi
{
    use FindsLearningGoal;
}
