<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Assistant\Application\KnowledgeIndex;
use Assistant\Infrastructure\FileTexts;
use Doctrine\DBAL\ParameterType;
use GuzzleHttp\Psr7\Response;
use Ramsey\Uuid\Uuid;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;
use ZipArchive;

/**
 * The files of the courses read by the assistant (lot 7, PR 4): the pages of a PDF, a Word file attached, what is
 * said in a sound sent with its times; each file read once, what it cost kept; what cannot be read set aside; no
 * sound sent to OpenAI without its key.
 */
final class KnowledgeFilesTest extends AssistantTestCase
{
    /** A WAV of one silent second's header: what `finfo` reads as an audio. */
    private const WAV = 'RIFF' . "\x24\x00\x00\x00" . 'WAVEfmt ' . "\x10\x00\x00\x00\x01\x00\x01\x00\x44\xAC\x00\x00\x88\x58\x01\x00\x02\x00\x10\x00" . 'data' . "\x00\x00\x00\x00";

    private string $base;
    private FakeGuardedClient $openAi;
    /** @var array<string,mixed> */
    private array $real = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->base = "/api/workspaces/{$this->c->id()}";
        $texts = $this->service(FileTexts::class);
        foreach (['http', 'apiKey', 'ffmpeg'] as $property) {
            $this->real[$property] = (new ReflectionProperty(FileTexts::class, $property))->getValue($texts);
        }
        $this->openAi = new FakeGuardedClient([]);
        $this->transcriber('test-key');
    }

    protected function tearDown(): void
    {
        $texts = $this->service(FileTexts::class);
        foreach ($this->real as $property => $value) {
            (new ReflectionProperty(FileTexts::class, $property))->setValue($texts, $value);
        }
        parent::tearDown();
    }

    public function testThePagesTheWordFileAndWhatIsSaidAreFoundOnce(): void
    {
        $this->openAi->answers[] = new Response(200, [], (string) json_encode(['language' => 'french', 'duration' => 95.4, 'segments' => [
            ['start' => 0.0, 'end' => 4.2, 'text' => ' Bonjour, voici comment exporter la paie du mois.'],
            ['start' => 4.2, 'end' => 9.0, 'text' => ' Ouvrez le module Paie, puis Export Excel.'],
        ]]));
        $course = $this->courseWithFiles();
        $this->service(KnowledgeIndex::class)->run();

        $read = $this->connection()->fetchAllAssociative('SELECT kind, status, content, cost_micro_usd FROM knowledge_file WHERE workspace_id = ? ORDER BY kind', [$this->c->workspace->getId()->getValue()->getBytes()], [ParameterType::BINARY]);
        self::assertSame(['docx', 'pdf', 'transcript'], array_column($read, 'kind'));
        self::assertSame(['ready', 'ready', 'ready'], array_column($read, 'status'));
        self::assertSame([1, 2], array_column(json_decode($read[1]['content'], true), 'page'));
        self::assertSame(9540, (int) $read[2]['cost_micro_usd'], '95.4 seconds at 0.006 USD a minute');
        self::assertCount(1, $this->openAi->requests, 'one sound sent');
        self::assertStringContainsString('name="model"', (string) $this->openAi->requests[0]->getBody());

        $index = $this->service(KnowledgeIndex::class);
        $page = $index->search($this->c->id(), [$course], 'annuler une facture validee avoir')[0];
        self::assertSame(['document', 'Les ventes › Procédure ventes.pdf, page 2'], [$page['kind'], substr($page['label'], strlen('Factures et paie › '))]);
        $said = $index->search($this->c->id(), [$course], 'exporter la paie Excel')[0];
        self::assertSame(['transcript', 0, 9000], [$said['kind'], $said['start_ms'], $said['end_ms']]);
        self::assertSame('document', $index->search($this->c->id(), [$course], 'poser un conge portail RH absences')[0]['kind'], 'the Word file attached');

        // Read again: nothing sent again, nothing paid again.
        $this->connection()->executeStatement("UPDATE knowledge_course SET indexed_at = '2000-01-01 00:00:00'");
        $index->run();
        self::assertCount(1, $this->openAi->requests);
    }

    public function testWhatCannotBeReadIsSetAsideAndSoundsWaitForTheKey(): void
    {
        $this->transcriber('');
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Divers']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $broken = $this->send('document', 'Abîmé.pdf', "%PDF-1.4\nrien\n%%EOF\n");
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'document', 'title' => 'Abîmé', 'file_id' => $broken]);
        $text = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Lire', 'body' => '<p>Le texte.</p>']))['data']['sections'][0]['lessons'][1]['id'];
        $this->request('POST', "$path/lessons/$text/resources", $this->c->creator, ['file_id' => $this->send('attachment', 'Notes.txt', "Des notes.\n")]);
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'audio', 'file_id' => $this->send('audio', 'Message.wav', self::WAV)]);
        self::assertSame(200, $this->request('PATCH', $path, $this->c->creator, ['status' => 'published'])->getStatusCode());
        $this->service(KnowledgeIndex::class)->run();

        $read = $this->connection()->fetchAllKeyValue('SELECT kind, status FROM knowledge_file WHERE workspace_id = ?', [$this->c->workspace->getId()->getValue()->getBytes()], [ParameterType::BINARY]);
        ksort($read);
        self::assertSame(['other' => 'skipped', 'pdf' => 'failed'], $read, 'the sound waits: no key');
        self::assertSame([], $this->openAi->requests);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM knowledge_course WHERE course_id = ?', [Uuid::fromString($course['id'])->getBytes()], [ParameterType::BINARY]), 'the course read all the same');
    }

    private function transcriber(string $key): void
    {
        $texts = $this->service(FileTexts::class);
        (new ReflectionProperty(FileTexts::class, 'http'))->setValue($texts, $this->openAi);
        (new ReflectionProperty(FileTexts::class, 'apiKey'))->setValue($texts, $key);
        // ffmpeg played: the input copied to the output (ConversationTest).
        (new ReflectionProperty(FileTexts::class, 'ffmpeg'))->setValue($texts, dirname(__DIR__, 2) . '/fake-whisper.sh');
    }

    /** A course: a PDF lesson of two pages, a text lesson with a Word file attached, a sound sent. Published. */
    private function courseWithFiles(): string
    {
        $course = $this->json($this->request('POST', "$this->base/courses", $this->c->creator, ['title' => 'Factures et paie']))['data'];
        $path = "$this->base/courses/{$course['id']}";
        $section = $course['sections'][0]['id'];
        $pdf = $this->send('document', 'Procédure ventes.pdf', self::pdf(['Menu Ventes : la liste des factures.', 'Pour annuler une facture validee, creez un avoir depuis le menu Ventes.']));
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'document', 'title' => 'Les ventes', 'file_id' => $pdf]);
        $view = $this->json($this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'text', 'title' => 'Les absences', 'body' => '<p>Les absences.</p>']))['data'];
        $joined = $this->request('POST', "$path/lessons/{$view['sections'][0]['lessons'][1]['id']}/resources", $this->c->creator, ['file_id' => $this->send('attachment', 'Congés.docx', self::docx('Pour poser un conge, ouvrez le portail RH puis Absences.'))]);
        self::assertContains($joined->getStatusCode(), [200, 201], (string) $joined->getBody());
        $this->request('POST', "$path/sections/$section/lessons", $this->c->creator, ['type' => 'audio', 'file_id' => $this->send('audio', 'Export de la paie.wav', self::WAV)]);
        $done = $this->request('PATCH', $path, $this->c->creator, ['status' => 'published']);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return $course['id'];
    }

    /** A small file sent whole and made ready (CourseFilesTest). */
    private function send(string $kind, string $name, string $bytes): string
    {
        $started = $this->request('POST', "$this->base/course-files", $this->c->creator, ['kind' => $kind, 'name' => $name, 'size' => strlen($bytes)]);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['data']['id'];
        $this->request('PUT', "$this->base/course-files/$id/parts/1", $this->c->creator, $bytes, ['Content-Type' => 'application/octet-stream']);
        $done = $this->request('POST', "$this->base/course-files/$id/complete", $this->c->creator);
        self::assertSame(200, $done->getStatusCode(), (string) $done->getBody());

        return $id;
    }

    /**
     * A real PDF, one line of text a page (Helvetica, without accents).
     *
     * @param list<string> $pages
     */
    private static function pdf(array $pages): string
    {
        $font = 3 + 2 * count($pages);
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>'];
        $kids = [];
        foreach ($pages as $i => $text) {
            [$page, $contents] = [3 + 2 * $i, 4 + 2 * $i];
            $kids[] = "$page 0 R";
            $stream = 'BT /F1 12 Tf 72 720 Td (' . addcslashes($text, '()\\') . ') Tj ET';
            $objects[$page] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents $contents 0 R /Resources << /Font << /F1 $font 0 R >> >> >>";
            $objects[$contents] = '<< /Length ' . strlen($stream) . " >>\nstream\n$stream\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pages) . ' >>';
        $objects[$font] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objects);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . 'trailer' . "\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** A real Word file of one paragraph. */
    private static function docx(string $text): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docx');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>' . htmlspecialchars($text) . '</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
