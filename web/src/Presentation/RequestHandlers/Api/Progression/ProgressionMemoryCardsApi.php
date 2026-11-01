<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Progression;

use Easy\Router\Attributes\Path;

#[Path('/memory-cards')]
abstract class ProgressionMemoryCardsApi extends ProgressionApi
{
    use FindsLearningMemoryCard;
}
