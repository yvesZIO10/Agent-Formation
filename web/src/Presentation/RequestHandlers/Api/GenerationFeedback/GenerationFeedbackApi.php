<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\GenerationFeedback;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/generation-feedback')]
abstract class GenerationFeedbackApi extends Api
{
}
