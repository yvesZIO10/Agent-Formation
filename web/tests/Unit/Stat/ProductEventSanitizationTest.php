<?php

declare(strict_types=1);

namespace Tests\Unit\Stat;

use PHPUnit\Framework\TestCase;
use Stat\Domain\ValueObjects\ProductEventAttribute;
use Stat\Domain\ValueObjects\ProductEventModule;

/**
 * The privacy contract of docs/ANALYTICS_EVENTS.md: no user content can
 * survive the attribute whitelist, whatever the client sends.
 */
final class ProductEventSanitizationTest extends TestCase
{
    public function testModelKeysAndErrorCategoriesPass(): void
    {
        self::assertSame(
            'fal-ai/flux-pro.v1_1:dev',
            ProductEventAttribute::sanitize('fal-ai/flux-pro.v1_1:dev')
        );
        self::assertSame('provider_failed', ProductEventAttribute::sanitize('provider_failed'));
    }

    public function testUppercaseIsNormalized(): void
    {
        self::assertSame('flux-pro', ProductEventAttribute::sanitize('FLUX-Pro'));
    }

    public function testPromptsAreRejectedBecauseOfSpaces(): void
    {
        self::assertSame('', ProductEventAttribute::sanitize('un chat astronaute sur mars'));
    }

    public function testUrlsAreRejected(): void
    {
        self::assertSame('', ProductEventAttribute::sanitize('https://private.example/img.png'));
    }

    public function testOverlongValuesAreRejected(): void
    {
        self::assertSame('', ProductEventAttribute::sanitize(str_repeat('a', 65)));
        self::assertSame(str_repeat('a', 64), ProductEventAttribute::sanitize(str_repeat('a', 64)));
    }

    public function testNonStringsAndLeadingSymbolsAreRejected(): void
    {
        self::assertSame('', ProductEventAttribute::sanitize(null));
        self::assertSame('', ProductEventAttribute::sanitize(['array']));
        self::assertSame('', ProductEventAttribute::sanitize('-starts-with-dash'));
        self::assertSame('', ProductEventAttribute::sanitize(''));
    }

    public function testModuleWhitelist(): void
    {
        self::assertSame('imagine', ProductEventModule::sanitize('imagine'));
        self::assertSame('video', ProductEventModule::sanitize(' VIDEO '));
        self::assertSame('', ProductEventModule::sanitize('writer'));
        self::assertSame('', ProductEventModule::sanitize(null));
    }
}
