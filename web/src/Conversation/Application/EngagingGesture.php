<?php

declare(strict_types=1);

namespace Conversation\Application;

/**
 * Which gestures in the Chrome of the creator, where their accounts are open, wait for their click. The extension says
 * what a gesture is on (copilot-extension/src/chrome-agent.js, `inspect`); it is judged here, so that a rule changes
 * without a new extension.
 *
 * To read, open, search or fill in is free. In doubt, a click.
 *
 * The browser that rehearses a scenario in the cloud follows the same rule, with the same words (`words()`,
 * demo-browser/cloud-capture.mjs, `engages`): there it stops, nobody is there to click.
 *
 * ponytail: the words of a button in two languages only; for the others the agent is told to ask by itself (`engages`).
 * The small model that guards the workstations (agent/src/claude.rs) can judge here too, the day this is not enough.
 */
final class EngagingGesture
{
    /** They act by themselves, on a button or on a link. */
    private const ACTS = 'envo[iy]|pa[iy]|supprim|retir|effac|vid|valid|confirm|approuv|accept|refus|rejet|sign|clôtur|résili|désabonn|autoris|transf[eéè]r|rembours|finalis|révoqu|enregistr|sauvegard';
    /** On a link, they only open the page where it is done. */
    private const STEPS = 'publi|ach[eè]t|command|réserv|abonn|invit|install|appel|partag|diffus|renouvel|déconnect';

    private const ACT = '(?:' . self::ACTS . ')(?:er|ez)|(?:j[’\']|je\s(?:m[’\'])?)(?:' . self::ACTS . ')e'
        . '|soumett(?:re|ez)|désinscri(?:re|vez)|annul(?:er|ez)\s(?:l[ae]s?|l[’\']\p{L}+|m(?:a|on|es)|ce(?:t|tte)?)|passer\s(?:\w+\s)?commande'
        . '|(?:send|submit|pay|delete|remove|erase|empty|confirm|approve|accept|agree|decline|reject|refuse|sign|unsubscribe|allow|authori[sz]e|grant|transfer|save|revoke|finali[sz]e)(?!\s?(?:in|up|out)\b)'
        . '|cancel\s(?:my|the|this|order|booking|reservation|subscription|plan|membership)|(?:place|complete)\s(?:\w+\s)?order|buy\snow|check\s?out';
    private const STEP = '(?:' . self::STEPS . ')(?:er|ez)|(?:j[’\']|je\s(?:m[’\'])?)(?:' . self::STEPS . ')e'
        . '|inscri(?:re|vez)|cré(?:er|ez)\s(?:un|mon|votre)\s(?:\w+\s)?compte|déconnexion|create\s(?:an?|my|your)\s(?:\w+\s)?account|sign\s?up|sign\s?out|log\s?out|order\snow';
    /** Words of English that also name a thing (« Post », « Book »): an act only where a name begins. */
    private const FIRST = 'publish|post|buy|book|reserve|subscribe|invite|install|call|share|register|oui|yes|ok|okay|d[’\']accord';
    private const BEFORE = '[\W_]*(?:(?:cliquez?\s(?:ici\s)?pour|click\s(?:here\s)?to|se|me|tout|tous|toutes?)\s|[sm][’\'])?';

    /** « Enregistrer le brouillon », « Effacer les filtres »: nothing that anyone else sees. */
    private const OWN = '\b(?:enregistr|sauvegard|save|effac|clear|supprim|remov|retir|delete)\w*\s(?:\S+\s){0,3}(?:brouillons?|drafts?|filtres?|filters?|recherches?|search(?:es)?)\b';
    /** On a link, at the head of its name only: the text of a line or of a card may hold any word. On a button, further too. */
    private const ON_LINK = '^' . self::BEFORE . '(?:' . self::ACT . ')(?!\p{L})';
    private const ON_BUTTON = '^' . self::BEFORE . '(?:' . self::ACT . '|' . self::STEP . '|' . self::FIRST . ')(?!\p{L})|^(?=.{0,60}$).*(?<!\p{L})(?:' . self::ACT . '|' . self::STEP . ')(?!\p{L})';

    private const ADDRESS = '(?<!\p{L})(?:accept|approve|confirm|respond|rsvp|validate|valider|verify|activate|refuse|decline|reject|unsubscribe|opt-?(?:in|out)|d[ée]sabonn\p{L}*|d[ée]sinscri\p{L}*|delete|destroy|remove|supprimer|cancel|annuler|pay|log-?(?:out|off)|sign-?out|d[ée]connexion)';
    /** « deleteUser » deletes, « deleted » tells. */
    private const ENDS = '(?-i:(?!\p{Ll}))';
    private const SEARCHED = ['q', 'query', 'search', 'recherche', 's', 'k', 'kw', 'keyword', 'keywords', 'text', 'term', 'terms'];

    /**
     * @param array<string,mixed> $on What the extension says of it.
     * @param ?string $key The key that is pressed; null for a click, or for a text that is only written.
     */
    public static function engages(array $on, ?string $key): bool
    {
        $is = $on['on'] ?? '';
        if ($is === 'text') {
            // Enter in a text: a search looks, a message leaves.
            return $key === 'Enter' && !($on['searches'] ?? false);
        }
        if ($is === 'page') {
            return !in_array($key, [null, 'Space'], true);
        }
        if (in_array($key, ['Backspace', 'Delete'], true)) {
            return true;
        }
        if ($on['cookies'] ?? false) {
            return false;
        }
        if (($on['submits'] ?? false) && !($on['searches'] ?? false)) {
            return true;
        }
        if (in_array($is, ['box', 'list'], true)) {
            return false;
        }
        $says = array_filter((array) ($on['says'] ?? []), 'is_string');
        $href = (string) ($on['href'] ?? '');
        // A drawing that names nothing, a page of another inside this one: nobody knows what it does.
        $known = $href !== '' || array_any($says, static fn(string $name): bool => preg_match('~[\p{L}\p{N}×✕✖⨯‹›«»<>←→↑↓+−…⋮⋯☰≡]~u', $name) === 1);

        return !$known || self::address($href) || (!($on['opens'] ?? false) && array_any($says, static fn(string $name): bool => self::says($name, $is === 'link')));
    }

    /** An address that acts as soon as it is opened: an invitation accepted, an order cancelled, an account left. */
    public static function address(string $url): bool
    {
        // The name of an article (« comment-supprimer-son-compte ») gives no order.
        $words = array_filter(explode('/', rawurldecode((string) parse_url($url, PHP_URL_PATH))), static fn(string $part): bool => count((array) preg_split('~[-_.\s]+~', $part)) <= 3);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $asked);
        array_walk_recursive($asked, static function (mixed $value, string|int $key) use (&$words): void {
            if (!in_array(strtolower((string) $key), self::SEARCHED, true)) {
                array_push($words, (string) $key, ...(preg_match('~\s~', (string) $value) === 1 ? [] : [(string) $value]));
            }
        });

        return array_any($words, static fn(string $word): bool => preg_match('~' . self::ADDRESS . self::ENDS . '~iu', $word) === 1);
    }

    /** @return array{own:string,button:string,link:string,address:string} Regular expressions that JavaScript reads too, with the flags `iu`. */
    public static function words(): array
    {
        return ['own' => self::OWN, 'button' => self::ON_BUTTON, 'link' => self::ON_LINK, 'address' => self::ADDRESS . '(?!\p{L})'];
    }

    private static function says(string $name, bool $link): bool
    {
        return preg_match('~' . ($link ? self::ON_LINK : self::ON_BUTTON) . '~iu', (string) preg_replace('~' . self::OWN . '~iu', ' ', $name)) === 1;
    }
}
