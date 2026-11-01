<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Community;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/community/[images|videos:type]')]
abstract class CommunityApi extends Api {}
