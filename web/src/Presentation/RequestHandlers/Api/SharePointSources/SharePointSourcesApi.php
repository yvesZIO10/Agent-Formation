<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\SharePointSources;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/workspaces/[uuid:workspace_id]/sources/sharepoint')]
abstract class SharePointSourcesApi extends Api {}
