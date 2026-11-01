<?php

declare(strict_types=1);

namespace Tests\Unit\Cron;

use Cron\Infrastructure\Listeners\CheckFolderBudgets;
use PHPUnit\Framework\TestCase;

/** t29: a folder is told at 80 % then 100 % of its monthly budget; a jump to 100 % says 100 %, not 80 % after it. */
final class CheckFolderBudgetsTest extends TestCase
{
    public function testTheHighestThresholdReachedIsTheOneSaid(): void
    {
        self::assertSame([], CheckFolderBudgets::reached(79));
        self::assertSame([80], CheckFolderBudgets::reached(80));
        self::assertSame([80], CheckFolderBudgets::reached(99));
        self::assertSame([100, 80], CheckFolderBudgets::reached(100));
        self::assertSame([100, 80], CheckFolderBudgets::reached(240));
    }
}
