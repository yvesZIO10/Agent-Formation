<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\Editing\CardRenderer;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Idea from Fal Agent, 29/09: cards and app screens drawn by the server, their text exact. */
final class CardRendererTest extends TestCase
{
    public function testACardIsDrawnInOrderWithItsText(): void
    {
        if (!function_exists('imagettftext')) { self::markTestSkipped('GD without FreeType'); }
        $card = CardRenderer::normalize(['width' => 540, 'height' => 960, 'background' => ['color' => '#102030'], 'elements' => [
            ['type' => 'box', 'x' => 0.1, 'y' => 0.6, 'w' => 0.8, 'h' => 0.2, 'color' => '#FF0000', 'radius' => 30],
            ['type' => 'text', 'text' => 'Eau de parfum — 25 000 FCFA, livrée à Abidjan', 'x' => 0.5, 'y' => 0.2, 'size' => 48, 'max_width' => 0.8],
        ]]);
        $image = imagecreatefromstring((new CardRenderer())->render($card, []));
        self::assertSame([540, 960], [imagesx($image), imagesy($image)]);
        self::assertSame(0x102030, imagecolorat($image, 5, 5) & 0xFFFFFF, 'background');
        self::assertSame(0xFF0000, imagecolorat($image, 270, 670) & 0xFFFFFF, 'box');
        self::assertSame(0x102030, imagecolorat($image, 55, 577) & 0xFFFFFF, 'the box’s rounded corner stays clear');
        $white = 0;
        for ($y = 190; $y < 480; $y += 2) { for ($x = 0; $x < 540; $x += 2) { $white += (imagecolorat($image, $x, $y) & 0xFFFFFF) === 0xFFFFFF ? 1 : 0; } }
        self::assertGreaterThan(200, $white, 'the text is drawn, wrapped over several lines');
    }

    public function testAWrongCardSaysWhy(): void
    {
        self::assertSame(['a', 'f'], CardRenderer::takes(CardRenderer::normalize(['background' => ['take' => 'a'], 'elements' => [['type' => 'text', 'text' => 'x', 'font' => 'f'], ['type' => 'image', 'take' => 'a']]])));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('elements[0].color');
        CardRenderer::normalize(['elements' => [['type' => 'box', 'color' => 'red']]]);
    }
}
