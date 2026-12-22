<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\Narrations;
use PHPUnit\Framework\TestCase;

final class NarrationModesTest extends TestCase
{
    public function testVisionModesAndExistingValues(): void
    {
        foreach (['keep_original' => Narrations::AUDIO_KEEP_ORIGINAL, 'voiceover_only' => Narrations::AUDIO_REPLACE, 'duck_with_cues' => Narrations::AUDIO_DUCK] as $input => $mode) {
            self::assertSame($mode, Narrations::normalizeRecommendation($input));
            self::assertSame($mode, Narrations::normalizeRecommendation($mode));
        }
        self::assertNull(Narrations::normalizeRecommendation([]));
    }
}
