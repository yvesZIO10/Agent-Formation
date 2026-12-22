<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use Learning\Application\DemoBrowserClient;
use PHPUnit\Framework\TestCase;

/**
 * The demo browser now holds a secret of its own instead of JWT_TOKEN: the
 * sandbox passwords saved before the change must stay readable.
 */
final class DemoBrowserSecretTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['DEMO_BROWSER_SECRET', 'JWT_TOKEN'] as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
    }

    public function testAPasswordSavedWithTheSessionKeyStaysReadable(): void
    {
        $this->set('JWT_TOKEN', str_repeat('j', 64));
        // Before: docker-compose gave the runner JWT_TOKEN as its secret.
        $this->set('DEMO_BROWSER_SECRET', str_repeat('j', 64));
        $saved = DemoBrowserClient::encryptSecret('mot-de-passe-demo');

        $this->set('DEMO_BROWSER_SECRET', str_repeat('d', 64));

        self::assertSame('mot-de-passe-demo', DemoBrowserClient::decryptSecret($saved));
        self::assertSame('nouveau', DemoBrowserClient::decryptSecret(DemoBrowserClient::encryptSecret('nouveau')));
    }

    public function testAForeignCiphertextStaysUnreadable(): void
    {
        $this->set('JWT_TOKEN', str_repeat('j', 64));
        $this->set('DEMO_BROWSER_SECRET', str_repeat('x', 64));
        $foreign = DemoBrowserClient::encryptSecret('secret');

        $this->set('DEMO_BROWSER_SECRET', str_repeat('d', 64));

        self::assertNull(DemoBrowserClient::decryptSecret($foreign));
    }

    private function set(string $name, string $value): void
    {
        putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }
}
