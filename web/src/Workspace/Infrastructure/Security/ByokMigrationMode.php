<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

enum ByokMigrationMode: string
{
    case DryRun = 'dry-run';
    case Migrate = 'migrate';
    case Verify = 'verify';
    case Rekey = 'rekey';
}
