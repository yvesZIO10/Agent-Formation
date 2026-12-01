<?php

declare(strict_types=1);

namespace Tests\Agent;

use Agent\Application\VisualEffects;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VisualEffectsTest extends TestCase
{
    public function testReadsAllEightSupportedEffectKinds(): void
    {
        $effects = VisualEffects::read([
            ['kind' => 'arrow', 'step' => 1, 'from' => [0.2, 0.3], 'to' => [0.6, 0.5], 'label' => 'Cliquez ici'],
            ['kind' => 'callout', 'step' => 2, 'x' => 0.4, 'y' => 0.4, 'title' => 'Paramètre clé', 'badge' => 'Astuce', 'anchor' => 'right'],
            ['kind' => 'spotlight', 'step' => 2, 'box' => [0.1, 0.2, 0.3, 0.2], 'dim' => 0.55],
            ['kind' => 'ripple', 'step' => 1, 'x' => 0.6, 'y' => 0.5, 'rings' => 3],
            ['kind' => 'zoom', 'step' => 3, 'x' => 0.5, 'y' => 0.5, 'scale' => 1.6],
            ['kind' => 'blur', 'step' => 3, 'box' => [0.7, 0.05, 0.25, 0.08], 'style' => 'mosaic'],
            ['kind' => 'keystroke', 'step' => 3, 'keys' => ['Ctrl', 'S'], 'position' => 'bottom-right'],
            ['kind' => 'motion_insert', 'start_ms' => 1000, 'end_ms' => 3500, 'headline' => 'Étape clé', 'subtitle' => 'Enregistrez avant de publier'],
        ], [1, 2, 3]);

        self::assertCount(8, $effects);
        self::assertSame('arrow', $effects[0]['kind']);
        self::assertTrue($effects[0]['curved']);
        self::assertSame('mosaic', $effects[5]['style']);
        self::assertSame(['Ctrl', 'S'], $effects[6]['keys']);
    }

    public function testRejectsUnknownStepAndOutOfRangeCoordinates(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VisualEffects::read([
            ['kind' => 'arrow', 'step' => 99, 'from' => [0.1, 0.1], 'to' => [0.5, 0.5]],
        ], [1, 2]);
    }

    public function testRejectsUnknownKind(): void
    {
        $this->expectException(InvalidArgumentException::class);
        VisualEffects::read([
            ['kind' => 'fireworks', 'step' => 1],
        ], [1]);
    }
}
