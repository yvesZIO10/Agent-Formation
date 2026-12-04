<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Laminas\Diactoros\StreamFactory;
use Laminas\Diactoros\UploadedFile;
use Psr\Http\Message\ResponseInterface;
use User\Domain\Entities\UserEntity;
use ZipArchive;

/**
 * « Importer un fichier » in a SOP: a Word file and a PDF come back as the Markdown of the SOP with their
 * structure, in the order one reads them; a scan is refused and leaves nothing behind; another company reaches
 * nothing.
 */
final class SopImportTest extends AgentTestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private string $sop;

    protected function setUp(): void
    {
        parent::setUp();
        $created = $this->request('POST', "/api/workspaces/{$this->c->id()}/knowledge/sop", $this->c->owner, ['title' => 'Clôture de caisse']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getBody());
        $this->sop = $this->json($created)['data']['id'];
    }

    public function testAWordFileComesBackWithItsHeadingsItsListAndItsTableInOrder(): void
    {
        $response = $this->import(self::docx(), 'Procédure caisse.docx');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = $this->json($response)['data'];

        self::assertSame('Procédure caisse', $data['title']);
        self::assertSame(1, $data['images']);
        self::assertMatchesRegularExpression(
            '~\A' . preg_quote(<<<'MD'
                # Clôture de caisse

                ## Étapes

                Compter **chaque soir**, *sans exception* : voir [le guide](https://example.com/guide).

                1. Compter les espèces
                   - Billets
                   - Pièces
                2. Déposer au coffre

                | Écart | Action |
                | --- | --- |
                | Moins de 1 000 F | Noter |
                | Plus de 1 000 F | Signaler |

                ![Image 1](
                MD, '~') . "/api/workspaces/{$this->c->id()}/knowledge/items/[0-9a-f-]{36}/file\\)\n\n### Contrôle\n\nLe gérant signe\\.\\z~",
            $data['markdown'],
        );
        self::assertSame(1, $this->stored('image'), 'the picture of the document is a file of the knowledge base');
    }

    public function testAPdfWithItsTextComesBackWithItsStructure(): void
    {
        $response = $this->import(self::pdf(
            'BT /F1 20 Tf 72 760 Td (Cloture de caisse) Tj ET'
            . ' BT /F1 11 Tf 72 730 Td (Le caissier compte les especes chaque soir, puis il range la caisse dans le coffre.) Tj ET'
            . ' BT /F1 11 Tf 72 716 Td (Il note le montant sur le bordereau.) Tj ET'
            . ' BT /F1 11 Tf 72 702 Td (Le gerant signe le bordereau.) Tj ET'
            . ' BT /F1 11 Tf 72 690 Td (\225) Tj ET BT /F1 11 Tf 90 690 Td (Billets) Tj ET'
            . ' BT /F1 11 Tf 72 676 Td (\225) Tj ET BT /F1 11 Tf 90 676 Td (Pieces) Tj ET'
            . ' BT /F1 11 Tf 72 640 Td (Ecart) Tj ET BT /F1 11 Tf 250 640 Td (Action) Tj ET'
            . ' BT /F1 11 Tf 72 622 Td (Moins de 1 000 F) Tj ET BT /F1 11 Tf 250 622 Td (Noter) Tj ET',
        ), 'cloture.pdf');
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        self::assertSame(<<<'MD'
            # Cloture de caisse

            Le caissier compte les especes chaque soir, puis il range la caisse dans le coffre. Il note le montant sur le bordereau.

            Le gerant signe le bordereau.

            - Billets
            - Pieces

            | Ecart | Action |
            | --- | --- |
            | Moins de 1 000 F | Noter |
            MD, $this->json($response)['data']['markdown']);
    }

    public function testAScanIsRefusedAndLeavesNothing(): void
    {
        // A page that is one picture, and a page whose only text is the hidden layer an OCR lays under the picture.
        $scans = [
            'q 595 0 0 842 0 0 cm /Im1 Do Q',
            'q 595 0 0 842 0 0 cm /Im1 Do Q BT 3 Tr /F1 11 Tf 72 730 Td (Texte reconnu par un OCR, que personne ne voit sur la page.) Tj ET',
        ];
        foreach ($scans as $page) {
            $response = $this->import(self::pdf($page), 'scan.pdf');
            self::assertSame(422, $response->getStatusCode(), (string) $response->getBody());
            self::assertSame('sop_import_scanned', $this->json($response)['code']);
            self::assertStringContainsString('Ce document est un scan', $this->json($response)['message']);
        }

        // A Word file that is only pictures of pages.
        $response = $this->import(self::docx('<w:p><w:r><w:drawing><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:embed="rId2"/></w:drawing></w:r></w:p>'), 'scan.docx');
        self::assertSame('sop_import_scanned', $this->json($response)['code']);

        self::assertSame(0, $this->stored('image'), 'nothing kept of what is refused');
        $sop = $this->json($this->request('GET', "/api/workspaces/{$this->c->id()}/knowledge/sop/{$this->sop}", $this->c->owner))['data'];
        self::assertSame('', trim((string) $sop['draft_markdown']), 'nothing written in the SOP');
    }

    public function testWhatIsNeitherWordNorPdfIsRefused(): void
    {
        $response = $this->import("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 an old .doc", 'ancien.doc');
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('sop_import_format', $this->json($response)['code']);

        $response = $this->import('%PDF-1.4 cut short', 'abime.pdf');
        self::assertSame('sop_import_unreadable', $this->json($response)['code']);

        self::assertSame(422, $this->request('POST', "/api/workspaces/{$this->c->id()}/knowledge/sop/{$this->sop}/import", $this->c->owner)->getStatusCode(), 'no file');
    }

    public function testOnlyThoseWhoWriteTheSopOfTheirCompanyImport(): void
    {
        self::assertSame(403, $this->import(self::docx(), 'a.docx', $this->c->learner)->getStatusCode(), 'a learner reads, at most');
        $other = $this->company('autre');
        self::assertContains($this->import(self::docx(), 'a.docx', $other->owner)->getStatusCode(), [403, 404], 'another company');
        self::assertSame(0, $this->stored('image'));
    }

    private function import(string $bytes, string $name, ?UserEntity $user = null): ResponseInterface
    {
        $file = new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, $name);

        return $this->request('POST', "/api/workspaces/{$this->c->id()}/knowledge/sop/{$this->sop}/import", $user ?? $this->c->owner, [], [], ['file' => $file]);
    }

    private function stored(string $kind): int
    {
        return (int) $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM kb_item WHERE workspace_id = ? AND kind = ?',
            [$this->c->workspace->getId()->getValue()->getBytes(), $kind],
            [ParameterType::BINARY, ParameterType::STRING],
        );
    }

    /** A Word file as Word writes it: styles for the headings, a numbering for the lists, a table, a picture. */
    private static function docx(?string $body = null): string
    {
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $p = static fn(string $text, string $props = ''): string => "<w:p><w:pPr>$props</w:pPr><w:r><w:t xml:space=\"preserve\">$text</w:t></w:r></w:p>";
        $item = static fn(string $text, int $num, int $level): string => $p($text, "<w:numPr><w:ilvl w:val=\"$level\"/><w:numId w:val=\"$num\"/></w:numPr>");
        $cell = static fn(string $text): string => '<w:tc>' . $p($text) . '</w:tc>';
        $body ??= $p('Clôture de caisse', '<w:pStyle w:val="Titre"/>')
            . $p('Étapes', '<w:pStyle w:val="Titre1"/>')
            . '<w:p><w:r><w:t xml:space="preserve">Compter </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>chaque </w:t></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>soir</w:t></w:r>'
            . '<w:r><w:t xml:space="preserve">, </w:t></w:r><w:r><w:rPr><w:i/></w:rPr><w:t>sans exception</w:t></w:r><w:r><w:t xml:space="preserve"> : voir </w:t></w:r>'
            . '<w:hyperlink r:id="rId1"><w:r><w:t>le guide</w:t></w:r></w:hyperlink><w:r><w:t>.</w:t></w:r></w:p>'
            . $item('Compter les espèces', 1, 0) . $item('Billets', 2, 1) . $item('Pièces', 2, 1) . $item('Déposer au coffre', 1, 0)
            . '<w:tbl><w:tr>' . $cell('Écart') . $cell('Action') . '</w:tr><w:tr>' . $cell('Moins de 1 000 F') . $cell('Noter') . '</w:tr><w:tr>' . $cell('Plus de 1 000 F') . $cell('Signaler') . '</w:tr></w:tbl>'
            . '<w:p><w:r><w:drawing><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:embed="rId2"/></w:drawing></w:r></w:p>'
            . $p('Contrôle', '<w:pStyle w:val="Titre2"/>')
            . $p('Le gérant signe.');
        $level = static fn(int $l, string $format): string => "<w:lvl w:ilvl=\"$l\"><w:numFmt w:val=\"$format\"/><w:pPr><w:ind w:left=\"" . 720 * ($l + 1) . '"/></w:pPr></w:lvl>';

        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', "<w:document $w><w:body>$body</w:body></w:document>");
        $zip->addFromString('word/styles.xml', "<w:styles $w>"
            . '<w:style w:type="paragraph" w:styleId="Titre"><w:name w:val="Title"/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Titre1"><w:name w:val="heading 1"/></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Titre2"><w:name w:val="heading 2"/></w:style></w:styles>');
        $zip->addFromString('word/numbering.xml', "<w:numbering $w>"
            . '<w:abstractNum w:abstractNumId="0">' . $level(0, 'decimal') . $level(1, 'decimal') . '</w:abstractNum>'
            . '<w:abstractNum w:abstractNumId="1">' . $level(0, 'bullet') . $level(1, 'bullet') . '</w:abstractNum>'
            . '<w:num w:numId="1"><w:abstractNumId w:val="0"/></w:num><w:num w:numId="2"><w:abstractNumId w:val="1"/></w:num></w:numbering>');
        $zip->addFromString('word/_rels/document.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://example.com/guide" TargetMode="External"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/></Relationships>');
        $zip->addFromString('word/media/image1.png', (string) base64_decode(self::PNG));
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    /** A PDF of one page, written by hand: its text in Helvetica, and a picture `/Im1` a page can draw. */
    private static function pdf(string $page): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> /XObject << /Im1 6 0 R >> >> >>',
            '<< /Length ' . strlen($page) . " >>\nstream\n$page\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
            "<< /Type /XObject /Subtype /Image /Width 1 /Height 1 /ColorSpace /DeviceGray /BitsPerComponent 8 /Length 1 >>\nstream\n\x80\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $n => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($n + 1) . " 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
