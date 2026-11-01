<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Log\AbstractLogger;
use Stringable;

final class PerformanceTestLogger extends AbstractLogger
{
    /** @var list<array<string,mixed>> */
    public array $records = [];

    public function log(
        $level,
        string|Stringable $message,
        array $context = [],
    ): void {
        $this->records[] = $context;
    }
}
