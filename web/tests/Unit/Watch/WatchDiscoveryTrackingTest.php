<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Watch\Infrastructure\Temporal\Execute\WatchDiscoverStage;

/** 24/09 : la même page Lenovo découverte trois fois, seul srsltid changeait. */
final class WatchDiscoveryTrackingTest extends TestCase
{
    public function testTrackingParametersDoNotMakeANewPage(): void
    {
        $key = (new \ReflectionMethod(WatchDiscoverStage::class, 'withoutTracking'))->getClosure(null);

        self::assertSame('https://www.lenovo.com/fr/glossary/ai/', $key('https://www.lenovo.com/fr/glossary/ai/?srsltid=AU7gw4X'));
        self::assertSame($key('https://site.example/a?srsltid=1&utm_source=x'), $key('https://site.example/a?srsltid=2'));
        // Un vrai paramètre de page reste : ce sont deux pages.
        self::assertSame('https://site.example/list?page=2', $key('https://site.example/list?page=2&gclid=abc'));
        self::assertNotSame($key('https://site.example/list?page=2'), $key('https://site.example/list?page=3'));
    }
}
