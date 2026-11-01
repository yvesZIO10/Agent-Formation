<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Response\PrivateFileResponse;

final class PrivateFileResponseTest extends TestCase
{
    public function testDocumentsAreForcedToDownloadAndCannotBeSniffed(): void
    {
        $response = new PrivateFileResponse('plain text', "notes\r\n.txt");

        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
        self::assertStringStartsWith(
            'attachment;',
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame("default-src 'none'; sandbox", $response->getHeaderLine('Content-Security-Policy'));
        self::assertStringNotContainsString("\r", $response->getHeaderLine('Content-Disposition'));
        self::assertStringNotContainsString("\n", $response->getHeaderLine('Content-Disposition'));
    }

    public function testInlineCanBeExplicitlyDisabled(): void
    {
        $webpHeader = "RIFF\x10\x00\x00\x00WEBPVP8 ";
        $response = new PrivateFileResponse($webpHeader, 'avatar.webp', false);

        self::assertStringStartsWith(
            'attachment;',
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertSame('application/octet-stream', $response->getHeaderLine('Content-Type'));
    }
}
