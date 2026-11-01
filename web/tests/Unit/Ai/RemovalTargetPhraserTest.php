<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Infrastructure\Services\FalAi\RemovalTargetPhraser;
use PHPUnit\Framework\TestCase;

/**
 * L'outil de suppression veut un nom d'objet anglais. Le filet : ne rien
 * réécrire quand on l'a déjà, réécrire dès qu'on a une consigne.
 */
final class RemovalTargetPhraserTest extends TestCase
{
    public function testAShortEnglishNounPassesThrough(): void
    {
        self::assertFalse(RemovalTargetPhraser::needsRewrite('red error banner'));
        self::assertFalse(RemovalTargetPhraser::needsRewrite('car'));
    }

    public function testAFrenchInstructionIsRewritten(): void
    {
        self::assertTrue(RemovalTargetPhraser::needsRewrite("supprime l'erreur rouge affichée"));
        self::assertTrue(RemovalTargetPhraser::needsRewrite('enlève la voiture'));
    }

    public function testALongEnglishSentenceIsRewritten(): void
    {
        self::assertTrue(RemovalTargetPhraser::needsRewrite('please remove the red banner at the top'));
    }
}
