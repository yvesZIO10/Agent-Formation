<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Exceptions\UnreadableDocumentException;
use Ai\Infrastructure\Services\DocumentReader\Readers\XmlDocumentReader;
use PHPUnit\Framework\TestCase;

final class XmlDocumentReaderSecurityTest extends TestCase
{
    public function testReadsOrdinaryXmlWithoutResolvingExternalResources(): void
    {
        $result = (new XmlDocumentReader())->read(
            '<?xml version="1.0"?><root><title>Safe</title></root>'
        );

        self::assertStringContainsString('/root[1]/title[1]: Safe', $result);
    }

    /** @dataProvider unsafeXml */
    public function testRejectsDoctypeAndEntityDeclarations(string $xml): void
    {
        $this->expectException(UnreadableDocumentException::class);
        (new XmlDocumentReader())->read($xml);
    }

    /** @return iterable<string,array{string}> */
    public static function unsafeXml(): iterable
    {
        yield 'external entity' => [
            '<?xml version="1.0"?><!DOCTYPE root [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root>&xxe;</root>',
        ];
        yield 'billion laughs seed' => [
            '<?xml version="1.0"?><!DOCTYPE root [<!ENTITY a "boom">]><root>&a;</root>',
        ];
    }
}
