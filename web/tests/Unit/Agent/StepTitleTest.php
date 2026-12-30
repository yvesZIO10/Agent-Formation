<?php

declare(strict_types=1);

namespace Tests\Unit\Agent;

use Agent\Application\MediaPlayback;
use PHPUnit\Framework\TestCase;

/** The title of a step in the guide, the player and the subtitles: never quotes in quotes (essai réel du 10/11). */
final class StepTitleTest extends TestCase
{
    public function testATargetDescribedWithItsLabelKeepsTheElementAndTheLabel(): void
    {
        $title = static fn(string $action, string $target, string $value = ''): string
            => MediaPlayback::title(1, ['action' => $action, 'cible' => $target, 'valeur' => $value]);

        self::assertSame('Étape 1 · Clic sur « Nouvelle facture »', $title('left_click', 'Nouvelle facture'));
        self::assertSame(
            'Étape 1 · Clic sur champ de recherche « Rechercher sur Wikipédia »',
            $title('left_click', 'Champ de recherche « Rechercher sur Wikipédia » en haut de la page, à gauche du bouton Rechercher'),
        );
        self::assertSame(
            "Étape 1 · Clic sur lien bleu « Côte d'Ivoire »",
            $title('left_click', "Lien bleu « Côte d'Ivoire » dans la première phrase de l'article, après « de la »"),
        );
        self::assertSame('Étape 1 · Saisir « Diallo » dans zone « Client »', $title('type', 'Zone « Client »', 'Diallo'));
        self::assertSame('Étape 1 · Saisir « Compte rendu »', $title('type', ' ', 'Compte rendu'), 'typed into the page: no empty quotes');
        self::assertSame('Étape 1 · Clic sur URL « /factures »', $title('left_click', 'URL « /factures » de la barre'), 'an acronym stays');
        self::assertSame('Étape 1 · Clic sur « Enregistrer »', $title('left_click', '« Enregistrer » en bas'));
        self::assertSame(
            'Étape 1 · Glisser de « Coin haut gauche de la toile » vers « Coin bas droit »',
            $title('left_click_drag', 'Coin haut gauche de la toile', 'Coin bas droit'),
            'a drag says where it starts and where it ends (essai Paint du 10/11)',
        );
    }
}
