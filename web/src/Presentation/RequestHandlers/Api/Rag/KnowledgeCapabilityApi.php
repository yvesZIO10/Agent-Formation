<?php

declare(strict_types=1);

namespace Presentation\RequestHandlers\Api\Rag;

use Easy\Router\Attributes\Path;
use Presentation\RequestHandlers\Api\Api;

#[Path('/workspaces/[uuid:workspace_id]/knowledge')]
abstract class KnowledgeCapabilityApi extends Api
{
}
