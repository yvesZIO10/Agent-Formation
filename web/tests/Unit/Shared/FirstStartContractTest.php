<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-005: .env.example keeps ENVIRONMENT=install for the web installer, so the
 * first start of the Docker stack must never copy it as is (/install open to
 * the first visitor).
 */
final class FirstStartContractTest extends TestCase
{
    public function testTheFirstStartNeverLeavesTheInstallerOpen(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/first-start.sh');

        self::assertStringNotContainsString('cp .env.example .env', $script);
        self::assertStringContainsString("s/^ENVIRONMENT=.*/ENVIRONMENT=prod/", $script);
        self::assertMatchesRegularExpression("/''\\|install\\)\\s+log \"ERROR: ENVIRONMENT[^\\n]*\\n\\s+exit 2/", $script);
    }
}
