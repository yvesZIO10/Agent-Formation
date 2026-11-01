<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

final class ByokMigrationReport
{
    public int $batches = 0;
    public int $records = 0;
    public int $candidates = 0;
    public int $migrated = 0;
    public int $rekeyed = 0;
    public int $verified = 0;
    public int $plaintextRemaining = 0;
    public int $failed = 0;
    public bool $remaining = false;

    public function isSuccessful(ByokMigrationMode $mode): bool
    {
        return $this->failed === 0
            && ($mode !== ByokMigrationMode::Verify
                || $this->plaintextRemaining === 0);
    }
}
