<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Performance;

use Psr\Log\AbstractLogger;
use Stringable;

final class SqlQueryCountingLogger extends AbstractLogger
{
    public function __construct(private PerformanceRecorder $performance)
    {
    }

    /** @param string|Stringable $message */
    public function log($level, $message, array $context = []): void
    {
        if (
            (string) $level === 'debug'
            && str_starts_with((string) $message, 'Executing ')
        ) {
            $this->performance->incrementSqlQueries();
        }
    }
}
