<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\RequestHandlers\RenderRequestHandler;

final class RenderRequestHandlerTest extends TestCase
{
    public function testHtmlDoesNotEmitMalformedDataOriginInCsp(): void
    {
        $response = RenderRequestHandler::html('<p>Preview</p>', 'data:', "'self'");

        $csp = $response->getHeaderLine('Content-Security-Policy');
        self::assertStringContainsString("img-src data:;", $csp);
        self::assertStringNotContainsString('data://', $csp);
        self::assertStringContainsString("frame-ancestors 'self'", $csp);
    }

    public function testHtmlIncludesStorageOriginWithPortInCsp(): void
    {
        $response = RenderRequestHandler::html('<p>Guide</p>', 'https://cdn.example.com:8443/bucket/key');

        $csp = $response->getHeaderLine('Content-Security-Policy');
        self::assertStringContainsString('img-src data: https://cdn.example.com:8443;', $csp);
        self::assertStringContainsString("frame-ancestors 'none'", $csp);
    }
}
