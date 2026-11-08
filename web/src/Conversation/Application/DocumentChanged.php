<?php

declare(strict_types=1);

namespace Conversation\Application;

use RuntimeException;

/** The document was saved meanwhile, from another tab or by Claude: read it again first. */
final class DocumentChanged extends RuntimeException
{
    public function __construct(public readonly int $latest)
    {
        parent::__construct("Le document a changé entre-temps : la version {$latest} est la dernière.");
    }
}
