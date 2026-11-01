<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/sessions/[uuid:session_id]/activities')]
abstract class ProgressionSessionActivitiesApi extends ProgressionApi
{
    use FindsCoachSession;
}
