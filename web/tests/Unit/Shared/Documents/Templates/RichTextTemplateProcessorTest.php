<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents\Templates;

use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\DocxOutputTemplateRenderer;
use ZipArchive;

/**
 * The prose a model writes used to reach Word as one flat paragraph, with the
 * characters that spell the formatting printed instead of the formatting.
 */
final class RichTextTemplateProcessorTest extends TestCase
{
    /** @var array<int,string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $path) {
            @unlink($path);
        }

        $this->paths = [];
    }

    public function testGeneratedHtmlBecomesRealWordParagraphs(): void
    {
        $xml = $this->renderToXml([
            'document_html' => '<h1>Cadrage</h1><p>Un <strong>point</strong> clé.</p>'
                . '<ul><li>Audit</li><li>Refonte</li></ul>',
        ]);

        // Several paragraphs where the template had one placeholder.
        self::assertGreaterThan(2, substr_count($xml, '<w:p>') + substr_count($xml, '<w:p '));

        // Bold is markup, not asterisks.
        self::assertStringContainsString('<w:b', $xml);

        // And the tags themselves never reach the page.
        self::assertStringNotContainsString('&lt;h1&gt;', $xml);
        self::assertStringNotContainsString('<h1>', $xml);

        self::assertStringContainsString('Cadrage', strip_tags($xml));
        self::assertStringContainsString('Refonte', strip_tags($xml));
    }

    public function testMarkupItCannotParseIsStillDelivered(): void
    {
        // A document that reads poorly beats an export that fails.
        $xml = $this->renderToXml(['document_html' => '<<< not markup >>>']);

        self::assertStringContainsString('not markup', strip_tags($xml));
    }

    public function testAnAmpersandInAValueDoesNotCorruptTheFile(): void
    {
        // PhpWord writes replacement values into the XML raw unless told
        // otherwise, and ships with that off: "Dupont & Fils" was enough to
        // produce a document Word refuses to open.
        $xml = $this->renderToXml(['document_html' => ''], '${client_name}', [
            'client_name' => 'Dupont & Fils <SARL>',
        ]);

        self::assertStringContainsString('Dupont &amp; Fils', $xml);
        self::assertStringContainsString('&lt;SARL&gt;', $xml);

        // The proof it is still a document: it parses.
        self::assertInstanceOf(\SimpleXMLElement::class, simplexml_load_string($xml));
    }

    public function testAnEmptyDocumentLeavesNoPlaceholderBehind(): void
    {
        $xml = $this->renderToXml(['document_html' => '']);

        self::assertStringNotContainsString('document_html', $xml);
    }

    /**
     * @param array<string,string> $scalars
     */
    private function renderToXml(
        array $scalars,
        string $placeholder = '${document_html}',
        array $extra = [],
    ): string {
        $word = new PhpWord();
        $word->addSection()->addText($placeholder);

        $path = $this->tempPath();
        WordIOFactory::createWriter($word, 'Word2007')->save($path);

        $rendered = (new DocxOutputTemplateRenderer())->render(
            (string) file_get_contents($path),
            'Export',
            [...$scalars, ...$extra]
        );

        $out = $this->tempPath();
        file_put_contents($out, $rendered->getContent());

        $zip = new ZipArchive();
        $zip->open($out);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }

    private function tempPath(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'richtext-test-') . '.docx';
        $this->paths[] = $path;

        return $path;
    }
}
