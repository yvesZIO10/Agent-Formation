<?php

declare(strict_types=1);

namespace Tests\Unit\Plugin;

use PHPUnit\Framework\TestCase;
use Plugin\Domain\ValueObjects\PluginHealth;

final class PluginHealthTest extends TestCase
{
    public function testHealthRecordExposesDiagnosticFieldsWithoutExecutableData(): void
    {
        $health = new PluginHealth(
            'vendor/plugin',
            'Bootstrap failed',
            'plugin.php',
            42,
            '4.1.0',
            '2026-07-11T00:00:00+00:00'
        );

        self::assertSame([
            'name' => 'vendor/plugin',
            'error' => 'Bootstrap failed',
            'file' => 'plugin.php',
            'line' => 42,
            'app_version' => '4.1.0',
            'updated_at' => '2026-07-11T00:00:00+00:00',
        ], $health->jsonSerialize());
    }
}
