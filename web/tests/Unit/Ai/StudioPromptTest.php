<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\StudioPrompt;
use PHPUnit\Framework\TestCase;

/** Le serveur compose l'invite du Studio comme le navigateur (tests/js/studio-prompt-parity.test.js). */
final class StudioPromptTest extends TestCase
{
    public function testTheServerComposesTheStudioPromptLikeTheBrowser(): void
    {
        $dir = dirname(__DIR__, 2) . '/Fixtures/';
        $cases = json_decode((string) file_get_contents($dir . 'studio-prompt-cases.json'), true);
        $expected = json_decode((string) file_get_contents($dir . 'studio-prompt-expected.json'), true);
        $got = array_map(fn ($c) => StudioPrompt::cinematic(StudioPrompt::styled($c['prompt'], $c['style']), $c['cinema']), $cases);
        self::assertSame($expected, $got);
    }
}
