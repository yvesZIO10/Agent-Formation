<?php

declare(strict_types=1);

namespace Option\Infrastructure\Security;

final class OptionSecretMigrationReport
{
    public int $records = 0;
    public int $encrypted = 0;
    public int $plaintext = 0;
    public int $migrated = 0;
    public int $rekeyed = 0;
    public int $verified = 0;
    public int $failed = 0;
    public bool $remaining = false;
    public ?string $nextCursor = null;

    public function isSuccessful(OptionSecretMigrationMode $mode): bool
    {
        if ($this->remaining || $this->failed > 0) {
            return false;
        }

        return $mode->value !== 'verify'
            || $this->plaintext === 0;
    }

    public function summary(OptionSecretMigrationMode $mode): string
    {
        return sprintf(
            'Option secrets %s: records=%d encrypted=%d plaintext=%d '
                . 'migrated=%d rekeyed=%d verified=%d failed=%d '
                . 'remaining=%s next_cursor=%s',
            $mode->value,
            $this->records,
            $this->encrypted,
            $this->plaintext,
            $this->migrated,
            $this->rekeyed,
            $this->verified,
            $this->failed,
            $this->remaining ? 'yes' : 'no',
            $this->nextCursor ?? 'none',
        );
    }
}
