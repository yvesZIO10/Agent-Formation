<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Infrastructure\Whisper;
use PHPUnit\Framework\TestCase;

final class WhisperTest extends TestCase
{
    public function testNormalizeLanguageDefaultsToFrenchAndAcceptsIsoOrLocaleCodes(): void
    {
        self::assertSame('fr', Whisper::normalizeLanguage(null));
        self::assertSame('fr', Whisper::normalizeLanguage(''));
        self::assertSame('fr', Whisper::normalizeLanguage('fr-FR'));
        self::assertSame('fr', Whisper::normalizeLanguage('FR_CA'));
        self::assertSame('en', Whisper::normalizeLanguage('en-US'));
        self::assertSame('es', Whisper::normalizeLanguage(' es '));
        self::assertSame('auto', Whisper::normalizeLanguage('auto'));
        self::assertSame('fr', Whisper::normalizeLanguage('not-a-valid-code!'));
    }

    public function testCleanRemovesSilenceMarkersAndHallucinations(): void
    {
        self::assertSame('', Whisper::clean(''));
        self::assertSame('', Whisper::clean('   ...  '));
        self::assertSame('', Whisper::clean('[BLANK_AUDIO]'));
        self::assertSame('', Whisper::clean('(Musique)'));
        self::assertSame('', Whisper::clean('Sous-titres réalisés par la communauté d\'Amara.org'));
        self::assertSame('', Whisper::clean('Merci d\'avoir regardé'));
        self::assertSame(
            'Comment créer un tableau dans Word ?',
            Whisper::clean("  [BLANK_AUDIO]  Comment créer\nun tableau dans Word ? (Musique) "),
        );
    }

    public function testAudioContextTightensShortClipsAndOmitsLongOrInvalidClips(): void
    {
        // Invalid / header-only / tiny test files omit -ac.
        self::assertNull(Whisper::audioContextForBytes(0));
        self::assertNull(Whisper::audioContextForBytes(44));
        self::assertNull(Whisper::audioContextForBytes(44 + 4000)); // 0.125 s

        // 1 s clip -> clamped to 256 frames (5.12 s window).
        self::assertSame(256, Whisper::audioContextForBytes(44 + 32000));

        // 3.3 s clip -> (3.3 + 3.5) * 50 = 340 -> rounded up to 384 (7.68 s window).
        self::assertSame(384, Whisper::audioContextForBytes(44 + (int) (3.3 * 32000)));

        // 5.1 s clip -> (5.1 + 3.5) * 50 = 430 -> rounded up to 448 (8.96 s window).
        self::assertSame(448, Whisper::audioContextForBytes(44 + (int) (5.1 * 32000)));

        // >= 22 s clips omit -ac so Whisper runs standard multi-window 30 s decoding.
        self::assertNull(Whisper::audioContextForBytes(44 + 22 * 32000));
        self::assertNull(Whisper::audioContextForBytes(44 + 60 * 32000));
    }
}
