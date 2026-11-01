<?php

declare(strict_types=1);

namespace Tests\Unit\Shared\Documents\Templates;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PhpOffice\PhpWord\IOFactory as WordIOFactory;
use PhpOffice\PhpWord\PhpWord;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Documents\Templates\OutputTemplateInventory;
use Shared\Infrastructure\Documents\Templates\UnreadableOutputTemplateException;
use Shared\Infrastructure\Documents\Templates\UnreadableOutputTemplateReason;
use ZipArchive;

/**
 * The inventory's promise is that a field it announces is a field the matching
 * renderer fills. Each case here builds a real file of the format, so the
 * promise is checked against the libraries the renderers actually use.
 */
final class OutputTemplateInventoryTest extends TestCase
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

    public function testItReadsFieldsAndCollectionsFromHtml(): void
    {
        $inventory = (new OutputTemplateInventory())->analyze(
            '<h1>${client_name}</h1>'
            . '<p>${document_content}</p>'
            . '<table><tr><td>${line_items.description}</td><td>${line_items.qty}</td></tr></table>'
            . '<p>${client_name}</p>',
            'html'
        );

        // Sorted and deduplicated, so the listing is stable between uploads.
        self::assertSame(['client_name', 'document_content'], $inventory['fields']);
        self::assertSame(['line_items' => ['description', 'qty']], $inventory['collections']);
    }

    public function testItReadsTheRoomAValueHasFromItsMaxFilter(): void
    {
        $inventory = (new OutputTemplateInventory())->analyze(
            '<h1>${type_concept|upper|max:30}</h1><p>${type_concept | max:40}</p>'
            . '<p>${marque}</p><td>${line_items.label|max:12}</td>',
            'html'
        );

        // The tightest slot wins: the value must fit everywhere it is printed.
        self::assertSame(['line_items.label' => 12, 'type_concept' => 30], $inventory['limits']);
        self::assertSame(['marque', 'type_concept'], $inventory['fields']);
    }

    public function testACollectionCellIsNeverCountedAsASingleValue(): void
    {
        $inventory = (new OutputTemplateInventory())->analyze(
            '${line_items.description}',
            'html'
        );

        self::assertSame([], $inventory['fields']);
        self::assertSame(['line_items' => ['description']], $inventory['collections']);
    }

    public function testItListsNamesRatherThanTokens(): void
    {
        $inventory = (new OutputTemplateInventory())->analyze(
            '${ client_name } ${signed_at | date:long} '
            . '${line_items.amount | currency:EUR}',
            'html'
        );

        // Stray spaces are tolerated by every renderer, and a filter belongs
        // to the token, not to the field it formats.
        self::assertSame(['client_name', 'signed_at'], $inventory['fields']);
        self::assertSame(['line_items' => ['amount']], $inventory['collections']);
    }

    public function testItStaysSilentAboutTokensTheRendererCannotFill(): void
    {
        $inventory = (new OutputTemplateInventory())->analyze(
            '${client-name} ${} ${trailing.}',
            'html'
        );

        // Dashes and empty names are not part of the syntax the renderers
        // search for. Announcing them would promise a fill that never happens.
        self::assertSame([], $inventory['fields']);
        self::assertSame([], $inventory['collections']);
    }

    public function testItReadsADocxThroughPhpWord(): void
    {
        $contents = $this->docx('Cher ${client_name},', '${line_items.description}');

        $inventory = (new OutputTemplateInventory())->analyze($contents, 'docx');

        self::assertSame(['client_name'], $inventory['fields']);
        self::assertSame(['line_items' => ['description']], $inventory['collections']);
    }

    public function testItReadsEveryCellOfAnXlsx(): void
    {
        $contents = $this->xlsx([
            ['Client', '${client_name}'],
            ['${line_items.description}', '${line_items.amount}'],
        ]);

        $inventory = (new OutputTemplateInventory())->analyze($contents, 'xlsx');

        self::assertSame(['client_name'], $inventory['fields']);
        self::assertSame(['line_items' => ['amount', 'description']], $inventory['collections']);
    }

    public function testItReadsPptxSlidesAndSpeakerNotes(): void
    {
        $contents = $this->pptx([
            // Present in every real deck, and what identifies the archive as
            // a presentation rather than some other Office file.
            'ppt/presentation.xml' => '<p:presentation/>',
            'ppt/slides/slide1.xml' => '<p:sld><a:t>${client_name}</a:t></p:sld>',
            'ppt/notesSlides/notesSlide1.xml' => '<p:notes><a:t>${generated_at}</a:t></p:notes>',
            'ppt/media/image1.png' => 'not xml ${ignored}',
        ]);

        $inventory = (new OutputTemplateInventory())->analyze($contents, 'pptx');

        self::assertSame(['client_name', 'generated_at'], $inventory['fields']);
    }

    public function testItKeepsTheSentenceASlideValueSitsIn(): void
    {
        $contents = $this->pptx([
            'ppt/presentation.xml' => '<p:presentation/>',
            'ppt/slides/slide1.xml' => '<p:sld>'
                . '<a:p><a:r><a:t>${marque|upper|max:25} SOUHAITE </a:t></a:r><a:r><a:t>${ambition|upper|max:40}</a:t></a:r></a:p>'
                . '<a:p><a:pPr/><a:r><a:t>${client|upper}</a:t></a:r></a:p>'
                . '<a:p><a:r><a:t>Lien : ${lien} &amp; co</a:t></a:r></a:p>'
                . '</p:sld>',
        ]);

        $inventory = (new OutputTemplateInventory())->analyze($contents, 'pptx');

        // Bare names, so the model reads the sentence and not the filters; a
        // paragraph that is only the value is no context at all.
        self::assertSame([
            'marque' => '${marque} SOUHAITE ${ambition}',
            'ambition' => '${marque} SOUHAITE ${ambition}',
            'lien' => 'Lien : ${lien} & co',
        ], $inventory['contexts']);
    }

    /**
     * @dataProvider unreadableFiles
     */
    public function testARefusalNamesTheCauseSoItCanBeFixed(
        string $contents,
        string $format,
        UnreadableOutputTemplateReason $reason,
        ?string $detected,
    ): void {
        try {
            (new OutputTemplateInventory())->analyze($contents, $format);
            self::fail('The file should have been refused.');
        } catch (UnreadableOutputTemplateException $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame($detected, $error->detectedFormat);
        }
    }

    /** @return iterable<string,array{string,string,UnreadableOutputTemplateReason,?string}> */
    public function unreadableFiles(): iterable
    {
        yield 'an empty file' => [
            '   ',
            'docx',
            UnreadableOutputTemplateReason::EMPTY_FILE,
            null,
        ];

        yield 'a PDF renamed to .docx' => [
            "%PDF-1.7\n...",
            'docx',
            UnreadableOutputTemplateReason::NOT_AN_OFFICE_FILE,
            'pdf',
        ];

        yield 'an old .doc' => [
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\x00", 32),
            'docx',
            UnreadableOutputTemplateReason::LEGACY_OFFICE_FORMAT,
            null,
        ];

        yield 'a password-protected file' => [
            "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"
                . "E\x00n\x00c\x00r\x00y\x00p\x00t\x00e\x00d\x00P\x00a\x00c\x00k\x00a\x00g\x00e\x00",
            'xlsx',
            UnreadableOutputTemplateReason::PASSWORD_PROTECTED,
            null,
        ];

        yield 'plain text' => [
            'this is not a docx',
            'docx',
            UnreadableOutputTemplateReason::NOT_AN_OFFICE_FILE,
            null,
        ];
    }

    public function testAnXlsxUploadedAsDocxSaysWhatItActuallyIs(): void
    {
        $contents = $this->xlsx([['${client_name}']]);

        try {
            (new OutputTemplateInventory())->analyze($contents, 'docx');
            self::fail('The file should have been refused.');
        } catch (UnreadableOutputTemplateException $error) {
            self::assertSame(
                UnreadableOutputTemplateReason::WRONG_OFFICE_FORMAT,
                $error->reason
            );
            self::assertSame('xlsx', $error->detectedFormat);
        }
    }

    public function testAnUnsupportedFormatIsRefused(): void
    {
        $this->expectException(UnreadableOutputTemplateException::class);

        (new OutputTemplateInventory())->analyze('anything', 'odt');
    }

    private function docx(string ...$lines): string
    {
        $word = new PhpWord();
        $section = $word->addSection();
        foreach ($lines as $line) {
            $section->addText($line);
        }

        $path = $this->tempPath('docx');
        WordIOFactory::createWriter($word, 'Word2007')->save($path);

        return (string) file_get_contents($path);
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

    /**
     * @param array<string,string> $parts
     */
    private function pptx(array $parts): string
    {
        $path = $this->tempPath('pptx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($parts as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();

        return (string) file_get_contents($path);
    }

    private function tempPath(string $extension): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inventory-test-') . '.' . $extension;
        $this->paths[] = $path;

        return $path;
    }
}
