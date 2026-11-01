<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/__removed_progression')]
abstract class ProgressionApi extends Api
{
    use AuthorizesProgressionAccess;
}
