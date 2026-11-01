<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/coach')]
abstract class CoachEndpointApi extends Api
{
    use AuthorizesProgressionAccess;
}
