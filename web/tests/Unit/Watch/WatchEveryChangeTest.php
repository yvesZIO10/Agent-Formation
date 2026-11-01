<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Watch\Application\Intelligence\WatchAlertPolicy;
use Watch\Application\Intelligence\WatchContentNormalizer;
use Watch\Application\Intelligence\WatchCorroborator;
use Watch\Application\Intelligence\WatchPageChangeSignals;
use Watch\Domain\Intelligence\WatchDocumentInput;
use Watch\Domain\ValueObjects\WatchSignalDisposition;

/** Trou n°14: with « report every change », a changed price alerts at once, without asking the AI. */
final class WatchEveryChangeTest extends TestCase
{
    public function testAChangedPassageBecomesAnImmediateSignalWithoutTheAi(): void
    {
        $pipeline = new WatchPageChangeSignals(new WatchContentNormalizer(), new WatchCorroborator(new WatchAlertPolicy()));
        $before = "Tarifs\nMis à jour le 24 octobre 2026.\nL'offre Pro coûte 99 € par mois.";
        $after = "Tarifs\nMis à jour le 25 octobre 2026.\nL'offre Pro coûte 119 € par mois.";

        $result = $pipeline->analyze([
            new WatchDocumentInput('https://tarifs.example', $after, 'text/plain', 'proof/now', previousContent: $before),
            new WatchDocumentInput('https://new.example', $after, 'text/plain', 'proof/first'),
        ]);

        self::assertCount(1, $result->signals);
        self::assertSame(WatchSignalDisposition::IMMEDIATE, $result->signals[0]->disposition);
        self::assertStringContainsString('99 €', $result->signals[0]->claim);
        self::assertStringContainsString('119 €', $result->signals[0]->claim);
        self::assertSame(0, $result->aiRequests);
    }

    /** 27/10: two changed price lines share words, but they are two changes, both kept. */
    public function testTwoChangesThatLookAlikeAreBothReported(): void
    {
        $pipeline = new WatchPageChangeSignals(new WatchContentNormalizer(), new WatchCorroborator(new WatchAlertPolicy()));
        $before = "Tarifs\nOffre Solo : 19 € par mois.\nOffre Équipe : 49 € par mois.";
        $after = "Tarifs\nOffre Solo : 25 € par mois.\nOffre Équipe : 59 € par mois.";

        $result = $pipeline->analyze([
            new WatchDocumentInput('https://tarifs.example', $after, 'text/plain', 'proof/now', previousContent: $before),
        ]);

        $claims = implode(' | ', array_map(static fn ($signal) => $signal->claim, $result->signals));
        self::assertCount(2, $result->signals, $claims);
        self::assertStringContainsString('59 €', $claims);
        self::assertStringContainsString('25 €', $claims);
    }
}
