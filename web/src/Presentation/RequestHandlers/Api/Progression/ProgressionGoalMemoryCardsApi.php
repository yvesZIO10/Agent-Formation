<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/goals/[uuid:goal_id]/memory-cards')]
abstract class ProgressionGoalMemoryCardsApi extends ProgressionApi
{
    use FindsLearningGoal;
}
