<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents\Templates;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\HtmlOutputTemplateRenderer;

final class HtmlOutputTemplateRendererTest extends TestCase
{
    public function testItRendersEscapedScalarsCollectionsAndRawDocumentHtml(): void
    {
        $renderer = new HtmlOutputTemplateRenderer();

        $result = $renderer->render(
            '<h1>${client_name}</h1><table><tr><td>${line_items.description}</td><td>${line_items.qty}</td></tr></table><section>${document_html}</section>',
            'Client export',
            [
                'client_name' => 'Acme & Partners',
                'document_html' => '<strong>Ready</strong>',
            ],
            [
                'line_items' => [
                    [
                        'description' => 'Audit & strategy',
                        'qty' => '2',
                    ],
                    [
                        'description' => '<script>alert(1)</script>',
                        'qty' => '1',
                    ],
                ],
            ]
        );

        self::assertSame('Client export.html', $result->getFilename());
        self::assertStringContainsString('Acme &amp; Partners', $result->getContent());
        self::assertStringContainsString('Audit &amp; strategy', $result->getContent());
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $result->getContent());
        self::assertStringContainsString('<strong>Ready</strong>', $result->getContent());
    }
}
