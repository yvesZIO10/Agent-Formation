<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Presentation\Response\DownloadResponse;

final class DownloadResponseTest extends TestCase
{
    public function testAnAccentedNameReachesTheBrowserIntact(): void
    {
        $response = new DownloadResponse('x', 'Présentation "Kaffa".pptx');

        self::assertSame(
            'attachment; filename="Pr__sentation _Kaffa_.pptx"; '
            . "filename*=UTF-8''Pr%C3%A9sentation%20%22Kaffa%22.pptx",
            $response->getHeaderLine('Content-Disposition')
        );
    }
}
