<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/coach/sessions/[uuid:session_id]')]
abstract class CoachSessionRecapApi extends Api
{
    use AuthorizesProgressionAccess;
    use FindsCoachSession;
}
