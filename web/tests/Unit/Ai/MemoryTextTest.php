<?php

declare(strict_types=1);

namespace Tests\Unit\Ai;

use Ai\Domain\Memory\MemoryText;
use PHPUnit\Framework\TestCase;

final class MemoryTextTest extends TestCase
{
    public function testHashIgnoresCasePunctuationAccentsAndSpacing(): void
    {
        $reference = MemoryText::hash('Je travaille dans le conseil.');

        self::assertSame($reference, MemoryText::hash('je travaille dans le conseil'));
        self::assertSame($reference, MemoryText::hash('  JE TRAVAILLE, DANS LE CONSEIL !  '));
    }

    public function testHashSeparatesGenuinelyDifferentFacts(): void
    {
        self::assertNotSame(
            MemoryText::hash('Habite a Lyon.'),
            MemoryText::hash('Habite a Paris.')
        );
    }

    public function testSimilarityIsOneForIdenticalTextAndZeroForDisjointText(): void
    {
        self::assertSame(1.0, MemoryText::similarity('les reunions du matin', 'les reunions du matin'));
        self::assertSame(0.0, MemoryText::similarity('arachides', 'reunions'));
    }

    public function testSimilarityStaysWithinBounds(): void
    {
        $score = MemoryText::similarity(
            'Utilisateur travaille comme directeur artistique.',
            'Utilisateur travaille comme directeur artistique dans une agence.'
        );

        self::assertGreaterThan(0.0, $score);
        self::assertLessThanOrEqual(1.0, $score);
    }

    /**
     * Le point qui justifie que la deduplication ne tranche pas les
     * contradictions : une contradiction et une variation compatible ont la
     * meme proximite lexicale.
     */
    public function testAContradictionScoresLikeACompatibleVariation(): void
    {
        $contradiction = MemoryText::similarity('Habite a Lyon depuis 2019', 'Habite a Paris depuis 2019');
        $variation = MemoryText::similarity('Utilisateur aime le cafe', 'Utilisateur aime le the');

        self::assertGreaterThan(0.0, $contradiction);
        self::assertGreaterThan(0.0, $variation);
        self::assertEqualsWithDelta($contradiction, $variation, 0.35);
    }

    public function testTokensDropFillerShorterThanThreeCharacters(): void
    {
        $tokens = MemoryText::tokens('les reunions du matin');

        self::assertArrayHasKey('reunions', $tokens);
        self::assertArrayHasKey('matin', $tokens);
        self::assertArrayHasKey('les', $tokens);
        self::assertArrayNotHasKey('du', $tokens);
    }

    public function testEmptyTextsAreConsideredIdentical(): void
    {
        self::assertSame(1.0, MemoryText::similarity('', ''));
        self::assertSame(0.0, MemoryText::similarity('quelque chose', ''));
    }
}
