<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Application\MissionTools;
use PHPUnit\Framework\TestCase;

/** t08, 29/09 : le balisage de citation de la recherche web ne part plus dans les livrables. */
final class CitationMarkupTest extends TestCase
{
    public function testTheQuotedTextStaysAndTheTagsGo(): void
    {
        self::assertSame('un bilan évoque un impact positif par le secteur ; le VTC (cité page 3).',
            MissionTools::withoutCitationMarkup('un bilan évoque (cite index="12-3">un impact positif</cite> par le secteur ; <cite index="1-1">le VTC</cite> (cité page 3).'));
        self::assertSame('Aucune balise ici (citer ses sources).', MissionTools::withoutCitationMarkup('Aucune balise ici (citer ses sources).'));
    }
}
