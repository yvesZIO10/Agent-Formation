<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Pdf\GuidePdf;

/** The written guide as a company hands it out (retours d'essai du 10/11), made for a hundred steps. */
final class GuidePdfTest extends TestCase
{
    public function testAHundredStepsHaveACoverATableOfContentsAndNumberedPages(): void
    {
        $image = self::jpeg(1280, 720);
        $steps = array_map(static fn(int $n): array => [
            'title' => "Clic sur « Bouton {$n} »",
            'comment' => "Cliquez sur le bouton {$n} pour continuer.",
            'image' => $image,
        ], range(1, 100));

        $pdf = (new GuidePdf())->render('Saisir une facture', 'Banque Atlantique', 'Voici comment saisir une facture.', $steps, 'La facture est enregistrée.', $image, '10/11/2026');

        self::assertStringStartsWith('%PDF-1.4', $pdf);
        preg_match('#/Type /Pages /Kids \[[^\]]*\] /Count (\d+)#', $pdf, $m);
        $pages = (int) $m[1];
        // A cover, four pages of contents (30 steps each), then two steps and their captures a page at most.
        self::assertGreaterThanOrEqual(1 + 4 + 50, $pages);
        self::assertStringContainsString('(GUIDE PAS ', $pdf);
        self::assertStringContainsString('(Sommaire)', $pdf);
        self::assertStringContainsString('(100.  Clic sur ', $pdf, 'every step in the contents');
        self::assertStringContainsString("(Page {$pages} / {$pages})", $pdf, 'the last page knows the total');
        self::assertStringContainsString('(Banque Atlantique)', $pdf);
        self::assertStringContainsString('(10/11/2026  ', $pdf);
        self::assertSame(101, substr_count($pdf, '/DCTDecode'), 'the logo and a capture per step');
        self::assertSame(100, substr_count($pdf, "\xC9TAPE "), 'each step announced, in Windows-1252');
    }

    public function testAStepNeverLeavesItsCaptureOnTheNextPage(): void
    {
        $tall = self::jpeg(1280, 720);
        $steps = array_map(static fn(int $n): array => ['title' => "Étape {$n}", 'comment' => str_repeat('Un commentaire assez long. ', 6), 'image' => $tall], range(1, 5));

        $pdf = (new GuidePdf())->render('Guide', 'Entreprise', '', $steps, '', null, '10/11/2026');

        // On each page of steps, as many captures as step labels: a step and its capture are together.
        preg_match_all('#stream\n(.*?)\nendstream#s', $pdf, $streams);
        foreach ($streams[1] as $content) {
            if (!str_contains($content, ' Tf ')) {
                continue;
            }
            self::assertSame(substr_count($content, "(\xC9TAPE "), substr_count($content, ' Do Q'), $content);
        }
    }

    private static function jpeg(int $w, int $h): string
    {
        $image = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
