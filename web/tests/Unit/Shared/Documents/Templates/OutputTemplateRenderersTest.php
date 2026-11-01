<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents\Templates;

use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\TemplateProcessor;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\DocxOutputTemplateRenderer;
use Shared\Infrastructure\Documents\Templates\HtmlOutputTemplateRenderer;
use Shared\Infrastructure\Documents\Templates\PptxOutputTemplateRenderer;
use Shared\Infrastructure\Documents\Templates\XlsxOutputTemplateRenderer;
use ZipArchive;

/**
 * The failures these cover were all silent: a wrong number, a broken table, a
 * placeholder that never resolved. Each case exercises a real file.
 */
final class OutputTemplateRenderersTest extends TestCase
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

    public function testDocxClonesTheRowEvenWhenTheDataStartsWithAnUnusedColumn(): void
    {
        // The template shows only the description; the data leads with a
        // column it never displays. Anchoring on the data's first key used to
        // make PhpWord throw "Can not clone row".
        $contents = $this->docxWithTable('${line_items.description}');

        $result = (new DocxOutputTemplateRenderer())->render(
            $contents,
            'Export',
            [],
            [
                'line_items' => [
                    ['internal_ref' => 'A-1', 'description' => 'Discovery'],
                    ['internal_ref' => 'A-2', 'description' => 'Build'],
                ],
            ]
        );

        $text = $this->docxText($result->getContent());

        self::assertStringContainsString('Discovery', $text);
        self::assertStringContainsString('Build', $text);
        self::assertStringNotContainsString('${line_items.description}', $text);
    }

    public function testDocxIgnoresACollectionTheTemplateDoesNotShow(): void
    {
        $contents = $this->docxWithTable('${line_items.description}');

        $result = (new DocxOutputTemplateRenderer())->render(
            $contents,
            'Export',
            [],
            ['payments' => [['amount' => '100']]]
        );

        // No anchor exists for it, so the export goes through untouched
        // instead of throwing.
        self::assertStringContainsString(
            '${line_items.description}',
            $this->docxText($result->getContent())
        );
    }

    public function testXlsxMovesFormulasDownWithTheClonedRow(): void
    {
        $contents = $this->xlsx([
            ['${line_items.qty}', '${line_items.price}', '=A1*B1'],
        ]);

        $result = (new XlsxOutputTemplateRenderer())->render(
            $contents,
            'Export',
            [],
            [
                'line_items' => [
                    ['qty' => '2', 'price' => '10'],
                    ['qty' => '3', 'price' => '20'],
                ],
            ]
        );

        $sheet = $this->readXlsx($result->getContent());

        // Every line used to carry the first line's formula, so an invoice
        // showed the same total on every row.
        self::assertSame('=A1*B1', $sheet->getCell('C1')->getValue());
        self::assertSame('=A2*B2', $sheet->getCell('C2')->getValue());
    }

    /** Audit Infosoluces C2-22 : une donnée commençant par « = » devenait une formule. */
    public function testXlsxWritesFilledDataAsTextNeverAsAFormula(): void
    {
        $contents = $this->xlsx([
            ['${client}', 'fixe'],
            ['${line_items.label}', '${line_items.qty}', '=B2*2'],
        ]);

        $result = (new XlsxOutputTemplateRenderer())->render(
            $contents,
            'Export',
            ['client' => '=HYPERLINK("https://evil.test","clic")'],
            ['line_items' => [
                ['label' => '=1+1', 'qty' => '3'],
                ['label' => 'Deux', 'qty' => '4'],
            ]]
        );

        $sheet = $this->readXlsx($result->getContent());

        self::assertSame('s', $sheet->getCell('A1')->getDataType());
        self::assertSame('=HYPERLINK("https://evil.test","clic")', $sheet->getCell('A1')->getValue());
        self::assertSame('s', $sheet->getCell('A2')->getDataType());
        // Les nombres restent des nombres, et la formule de l'auteur suit sa ligne.
        self::assertSame('n', $sheet->getCell('B2')->getDataType());
        self::assertSame('=B3*2', $sheet->getCell('C3')->getValue());
    }

    /** Audit Infosoluces C2-22 : « [] » passé par référence faisait planter tout export de texte. */
    public function testXlsxGeneratorExportsPlainText(): void
    {
        $contents = (new \Shared\Infrastructure\Documents\XlsxGenerator())->generate('Notes', "Première ligne\nDeuxième ligne");

        self::assertSame('Première ligne', (string) $this->readXlsx($contents)->getCell('A1')->getValue());
    }

    public function testHtmlKeepsANestedTableInsideItsRow(): void
    {
        $result = (new HtmlOutputTemplateRenderer())->render(
            '<table><tr><td>${line_items.label}'
            . '<table><tr><td>detail</td></tr></table>'
            . '</td></tr></table>',
            'Export',
            [],
            ['line_items' => [['label' => 'One'], ['label' => 'Two']]]
        );

        $html = $result->getContent();

        // The non-greedy expression cut the outer row at the inner </tr>.
        self::assertSame(2, substr_count($html, '<td>detail</td>'));
        self::assertStringContainsString('One', $html);
        self::assertStringContainsString('Two', $html);
        self::assertSame(
            substr_count($html, '<tr>'),
            substr_count($html, '</tr>')
        );
    }

    public function testPptxFillsATokenPowerPointSplitAcrossRuns(): void
    {
        $contents = $this->pptx(
            '<p:sld><a:p><a:r><a:t>${client</a:t></a:r>'
            . '<a:r><a:t>_name}</a:t></a:r></a:p></p:sld>'
        );

        $result = (new PptxOutputTemplateRenderer())->render(
            $contents,
            'Export',
            ['client_name' => 'Acme'],
        );

        $slide = $this->pptxSlide($result->getContent());

        self::assertStringContainsString('Acme', $slide);
        self::assertStringNotContainsString('${client', $slide);
    }

    private function docxWithTable(string $cell): string
    {
        $word = new PhpWord();
        $section = $word->addSection();
        $table = $section->addTable();
        $table->addRow();
        $table->addCell()->addText($cell);

        $path = $this->tempPath('docx');
        WordIOFactory::createWriter($word, 'Word2007')->save($path);

        return (string) file_get_contents($path);
    }

    private function docxText(string $contents): string
    {
        $path = $this->tempPath('docx');
        file_put_contents($path, $contents);

        $zip = new ZipArchive();
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        return strip_tags($xml);
    }

    /**
     * @param array<int,array<int,string>> $rows
     */
    private function xlsx(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1');

        $path = $this->tempPath('xlsx');
        (new XlsxWriter($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return (string) file_get_contents($path);
    }

    private function readXlsx(string $contents): \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet
    {
        $path = $this->tempPath('xlsx');
        file_put_contents($path, $contents);

        return (new XlsxReader())->load($path)->getActiveSheet();
    }

    private function pptx(string $slide): string
    {
        $path = $this->tempPath('pptx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('ppt/presentation.xml', '<p:presentation/>');
        $zip->addFromString('ppt/slides/slide1.xml', $slide);
        $zip->close();

        return (string) file_get_contents($path);
    }

    private function pptxSlide(string $contents): string
    {
        $path = $this->tempPath('pptx');
        file_put_contents($path, $contents);

        $zip = new ZipArchive();
        $zip->open($path);
        $slide = (string) $zip->getFromName('ppt/slides/slide1.xml');
        $zip->close();

        return $slide;
    }

    private function tempPath(string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'renderer-test-') . '.' . $extension;
        $this->paths[] = $path;

        return $path;
    }
}
