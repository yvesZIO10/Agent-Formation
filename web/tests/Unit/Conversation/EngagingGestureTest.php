<?php

declare(strict_types=1);

namespace Tests\Unit\Conversation;

use Conversation\Application\EngagingGesture;
use PHPUnit\Framework\TestCase;

/** Which gestures in the Chrome of a creator wait for their click. */
final class EngagingGestureTest extends TestCase
{
    /** @dataProvider buttons */
    public function testAButtonWaitsWhenItsNameIsAnActThatEngages(string $name, bool $waits, bool $link = false): void
    {
        self::assertSame($waits, EngagingGesture::engages(['on' => $link ? 'link' : 'button', 'says' => [$name], 'href' => $link ? 'https://exemple.ci/page' : ''], null));
    }

    /** @return iterable<string,array{0:string,1:bool,2?:bool}> */
    public static function buttons(): iterable
    {
        foreach ([
            'Envoyer', 'ENVOYER', 'Envoyez votre demande', 'Tout supprimer', 'Oui, supprimer', 'OK', 'Payer 12 000 FCFA', 'Publier', 'Valider le panier', 'Confirmer', 'Vider la corbeille',
            'Je confirme ma commande', 'J’accepte', 'Passer la commande', 'Annuler l’abonnement', 'Se désabonner', 'Enregistrer', 'Enregistrer le brouillon et envoyer', 'Clôturer l’exercice',
            'Signer', 'Déconnexion', 'Créer un compte', 'Vérifier et publier', 'Transférer', 'S’abonner', 'Partager',
            'Send', 'Send now', 'Delete', 'Yes, delete it', 'Place order', 'Buy now', 'Review and submit', 'Subscribe', 'Post', 'Sign', 'Sign up', 'Log out', 'Save changes', 'Cancel my subscription', 'Accept invitation',
            'Oui, je confirme la suppression définitive de mon compte et de toutes les données qu’il contient',
        ] as $name) {
            yield "waits: {$name}" => [$name, true];
        }
        foreach ([
            'Suivant', 'Voir le détail', 'Rechercher', 'Annuler', 'Fermer', '×', '→', 'Nouveau message', 'Répondre', 'Ajouter au panier', 'Commandes', 'Paiements', 'Confirmation', 'Publications', 'Validation des acquis',
            'Enregistrer le brouillon', 'Effacer les filtres', 'Sign in', 'Se connecter', 'Next', 'Posts', 'Bookings', 'Show more', 'Provider', 'Vidéos', 'Signature', 'Save draft', 'Paramètres', 'Settings',
            // The text of a whole line: a word in it is no act.
            'Awa Koné — Merci d’envoyer le contrat signé avant vendredi, et de confirmer la date de la réunion — 10:30',
        ] as $name) {
            yield "free: {$name}" => [$name, false];
        }
        // A link opens a page, where the act has its own button; unless it says that it acts.
        yield 'a link to a booking page' => ['Réserver une démonstration', false, true];
        yield 'a link to an article' => ['Comment supprimer son compte', false, true];
        yield 'a link that deletes' => ['Supprimer', true, true];
        yield 'a link that confirms' => ['Cliquez ici pour confirmer votre adresse', true, true];
    }

    /** demo-browser/cloud-capture.mjs reads them with the flags `iu`: nothing that only PHP knows. */
    public function testTheWordsAreReadByJavaScriptToo(): void
    {
        foreach (EngagingGesture::words() as $name => $words) {
            self::assertDoesNotMatchRegularExpression('~\(\?(?![:=!]|<[=!])|\\\\[AzZhHRKXQEG]|[*+?]\+|\[\[?:~', $words, $name);
            self::assertStringNotContainsString('~', $words, $name);
        }
    }

    /** @dataProvider addresses */
    public function testAnAddressThatActsWhenItIsOpenedWaits(string $address, bool $waits): void
    {
        self::assertSame($waits, EngagingGesture::address($address));
    }

    /** @return iterable<array{string,bool}> */
    public static function addresses(): iterable
    {
        yield ['https://exemple.ci/invitations/12/accept', true];
        yield ['https://exemple.ci/lettre/desabonnement?u=awa', true];
        yield ['https://exemple.ci/compte?action=delete&id=4', true];
        yield ['https://exemple.ci/users/deleteUser/4', true];
        yield ['https://exemple.ci/verify-email/abc', true];
        yield ['https://exemple.ci/logout', true];
        yield ['https://exemple.ci/d%C3%A9sinscription', true];
        yield ['https://exemple.ci/', false];
        yield ['https://exemple.ci/commandes/12', false];
        yield ['https://exemple.ci/payments', false];
        yield ['https://exemple.ci/blog/comment-supprimer-un-compte-client', false];
        yield ['https://exemple.ci/search?q=cancel+a+plan', false];
        yield ['https://exemple.ci/search?q=delete', false];
    }

    /**
     * @dataProvider gestures
     * @param array<string,mixed> $on
     */
    public function testAGestureIsJudgedOnWhatItIsOn(string $why, array $on, ?string $key, bool $waits): void
    {
        self::assertSame($waits, EngagingGesture::engages($on, $key), $why);
    }

    /** @return iterable<array{string,array<string,mixed>,?string,bool}> */
    public static function gestures(): iterable
    {
        yield ['to write is free', ['on' => 'text', 'says' => ['Envoyer un message']], null, false];
        yield ['Enter leaves with a message', ['on' => 'text', 'says' => ['Message']], 'Enter', true];
        yield ['Enter looks for something', ['on' => 'text', 'searches' => true, 'submits' => true], 'Enter', false];
        yield ['a letter is deleted in a text', ['on' => 'text'], 'Backspace', false];
        yield ['the selected line is deleted', ['on' => 'button', 'says' => ['Facture 12']], 'Delete', true];
        yield ['Enter on a page where nothing is chosen', ['on' => 'page'], 'Enter', true];
        yield ['a page is moved down', ['on' => 'page'], 'Space', false];
        yield ['a click beside', ['on' => 'page'], null, false];
        yield ['a form leaves, whatever its button says', ['on' => 'button', 'says' => ['Continuer'], 'submits' => true], null, true];
        yield ['a search form', ['on' => 'button', 'says' => ['Rechercher'], 'submits' => true, 'searches' => true], null, false];
        yield ['a form that says it searches, and deletes', ['on' => 'button', 'says' => ['Supprimer'], 'submits' => true, 'searches' => true], null, true];
        yield ['a form that only reads, at an address that acts', ['on' => 'button', 'says' => ['Continuer'], 'submits' => true, 'searches' => true, 'href' => 'https://exemple.ci/commande/confirm'], null, true];
        yield ['a box of a form waits for its button', ['on' => 'box', 'says' => ['J’accepte les conditions']], null, false];
        yield ['a cookie banner', ['on' => 'button', 'says' => ['Tout accepter'], 'cookies' => true], null, false];
        yield ['a menu is opened', ['on' => 'button', 'says' => ['Supprimer…'], 'opens' => true], null, false];
        yield ['a drawing without a name', ['on' => 'button', 'says' => ['➤']], null, true];
        yield ['nobody knows what it is', ['on' => 'closed', 'says' => []], null, true];
        yield ['what is not seen but said', ['on' => 'button', 'says' => ['Suivant', 'Supprimer le compte']], null, true];
        yield ['an extension that says nothing', [], null, true];
    }
}
