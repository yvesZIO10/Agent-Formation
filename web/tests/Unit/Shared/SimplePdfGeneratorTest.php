<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\Pdf\SimplePdfGenerator;

/** The PDF of the written guide (lot 5, D): text, and JPEG images where their line names them. */
final class SimplePdfGeneratorTest extends TestCase
{
    public function testTheImagesAreDrawnWhereTheyAreNamed(): void
    {
        $jpeg = self::jpeg(1280, 720);
        $pdf = (new SimplePdfGenerator())->generate(
            'Saisir une facture',
            "Introduction.\n\n## Étape 1 · Clic sur « Nouvelle »\n![](image:0)\n![](image:1)\n![](image:9)",
            [$jpeg, 'pas une image'],
            self::jpeg(200, 50),
        );

        self::assertStringStartsWith('%PDF-1.4', $pdf);
        self::assertSame(2, substr_count($pdf, '/DCTDecode'), 'the logo and the one JPEG; nothing else is drawn');
        self::assertStringContainsString('/Width 1280 /Height 720 /ColorSpace /DeviceRGB', $pdf);
        self::assertStringContainsString($jpeg, $pdf, 'carried as it is');
        self::assertMatchesRegularExpression('/q 483\.28 0 0 271\.84 56\.00 [\d.]+ cm \/Im0 Do Q/', $pdf, 'across the page, by its ratio');
        self::assertStringContainsString("(\xC9tape 1 \xB7 Clic sur \xAB Nouvelle \xBB)", $pdf, 'in Windows-1252');
        self::assertStringNotContainsString('image:', $pdf);
    }

    public function testAnImageThatDoesNotFitGoesOnTheNextPage(): void
    {
        $lines = implode("\n", array_fill(0, 6, '![](image:0)'));
        $pdf = (new SimplePdfGenerator())->generate('Guide', $lines, [self::jpeg(1280, 720)]);
        // 272 pt an image, about 720 pt a page: two on a page, three pages.
        self::assertSame(3, substr_count($pdf, '/Type /Page '));
        self::assertSame(1, substr_count($pdf, '/DCTDecode'), 'one image object, drawn six times');
    }

    private static function jpeg(int $w, int $h): string
    {
        $image = imagecreatetruecolor($w, $h);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }
}
