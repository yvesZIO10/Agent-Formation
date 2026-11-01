<?php

declare(strict_types=1);

namespace Tests\Unit\ClientPresentation;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\ClientPresentationPublicAssetRequestHandler as Handler;

/** The client page serves a video in parts, so the browser can seek in it (e26). */
final class ClientPresentationAssetRangeTest extends TestCase
{
    public function testRangesAskedByTheBrowser(): void
    {
        $this->assertSame([0, 99], Handler::range('bytes=0-', 100));
        $this->assertSame([10, 20], Handler::range('bytes=10-20', 100));
        $this->assertSame([50, 99], Handler::range('bytes=50-500', 100));
        $this->assertSame([90, 99], Handler::range('bytes=-10', 100));
    }

    public function testNoRangeSendsTheWholeFileAndAnOutsideOneIsRefused(): void
    {
        $this->assertNull(Handler::range('', 100));
        $this->assertNull(Handler::range('bytes=1-2,5-6', 100));
        $this->assertFalse(Handler::range('bytes=100-', 100));
        $this->assertFalse(Handler::range('bytes=20-10', 100));
    }
}
