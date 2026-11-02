<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/** US-005: the first start generates its secrets once and needs no web installer. */
final class FirstStartContractTest extends TestCase
{
    public function testTheFirstStartGeneratesEverySecretOnce(): void
    {
        $root = dirname(__DIR__, 3);
        $script = (string) file_get_contents($root . '/scripts/first-start.sh');
        $example = (string) file_get_contents($root . '/.env.example');

        self::assertStringContainsString('ENVIRONMENT=prod', $example);
        self::assertStringContainsString('generate_secrets >> .env', $script);
        self::assertStringContainsString('nothing is overwritten', $script);
    }
}
