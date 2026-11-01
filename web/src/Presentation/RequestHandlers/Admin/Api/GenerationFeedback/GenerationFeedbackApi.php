<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Admin\Api\GenerationFeedback;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Admin\Api\AdminApi;

#[Path('/generation-feedback')]
abstract class GenerationFeedbackApi extends AdminApi
{
}
