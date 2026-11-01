<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Microsoft;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/workspaces/[uuid:workspace_id]/microsoft')]
abstract class MicrosoftWorkspaceApi extends Api
{
}
