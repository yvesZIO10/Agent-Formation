<?php

declare(strict_types=1);

namespace Tests\Unit\Watch;

use PHPUnit\Framework\TestCase;
use Watch\Application\Intelligence\WatchPageChanges;

/** Trou n°14: every change of a page is reported, dates, times and counters aside. */
final class WatchPageChangesTest extends TestCase
{
    private const PAGE = "Tarifs 2026\nMis à jour le 24 octobre 2026 à 08:44. 1 245 vues.\n"
        . "L'offre Essentiel coûte 49 € par mois. L'offre Pro coûte 99 € par mois.\n"
        . "Ouvert du lundi au vendredi.\nPublié il y a 3 minutes.";

    public function testAPriceChangedInALongPageIsReportedWithItsBeforeAndAfter(): void
    {
        $changed = str_replace('99 €', '119 €', self::PAGE);

        self::assertSame(
            [['before' => "L'offre Pro coûte 99 € par mois.", 'after' => "L'offre Pro coûte 119 € par mois."]],
            (new WatchPageChanges())->between(self::PAGE, $changed),
        );
    }

    public function testOnlyTheDateTheTimeOrTheCountersChangingIsNotAChange(): void
    {
        $changed = str_replace(
            ['24 octobre 2026 à 08:44', '1 245 vues', 'il y a 3 minutes'],
            ['25 octobre 2026 à 09:10', '1 310 vues', 'il y a 12 minutes'],
            self::PAGE,
        );

        self::assertSame([], (new WatchPageChanges())->between(self::PAGE, $changed));
    }

    public function testAddedOrRemovedPassagesAndOpeningDaysAreReported(): void
    {
        $changed = str_replace('Ouvert du lundi au vendredi.', 'Ouvert du lundi au samedi.', self::PAGE)
            . "\nNouvelle offre Agence à 199 € par mois.";

        $pairs = (new WatchPageChanges())->between(self::PAGE, $changed);

        self::assertSame(['before' => 'Ouvert du lundi au vendredi.', 'after' => 'Ouvert du lundi au samedi.'], $pairs[0]);
        self::assertSame(['before' => '', 'after' => 'Nouvelle offre Agence à 199 € par mois.'], $pairs[1]);
    }
}
