<?php

declare(strict_types=1);

namespace Assistant\Application;

use Transliterator;

/**
 * The words of a text as the index weighs them (lot 7): lower case, without accents, the empty words of French and
 * English left out, a plural cut to its singular; each word a number, how often it comes its weight. The index adds
 * how rare the word is among the fragments (IDF): a search by words, beside the search by meaning.
 */
final class Words
{
    private const STOP = [
        'au', 'aux', 'avec', 'ce', 'ces', 'cet', 'cette', 'comment', 'dans', 'de', 'des', 'du', 'elle', 'en', 'est', 'et',
        'il', 'ils', 'je', 'la', 'le', 'les', 'leur', 'leurs', 'ma', 'mais', 'me', 'mes', 'mon', 'ne', 'nous', 'on', 'ou',
        'par', 'pas', 'pour', 'qu', 'que', 'quel', 'quelle', 'qui', 'sa', 'se', 'ses', 'son', 'sur', 'ta', 'te', 'tes',
        'ton', 'tu', 'un', 'une', 'vos', 'votre', 'vous', 'y', 'a', 'an', 'and', 'are', 'how', 'in', 'is', 'it', 'of',
        'on', 'or', 'the', 'to', 'what', 'with',
    ];

    private static ?Transliterator $plain = null;

    /**
     * @return array{indices: list<int>, values: list<float>}
     */
    public static function vector(string $text): array
    {
        $counts = [];
        foreach (self::of($text) as $word) {
            $index = crc32($word);
            $counts[$index] = ($counts[$index] ?? 0) + 1;
        }
        ksort($counts);

        return ['indices' => array_keys($counts), 'values' => array_map('floatval', array_values($counts))];
    }

    /** @return list<string> */
    public static function of(string $text): array
    {
        self::$plain ??= Transliterator::create('Any-Latin; Latin-ASCII; Lower()');
        $plain = self::$plain?->transliterate($text) ?: mb_strtolower($text);
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', $plain, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (in_array($word, self::STOP, true)) {
                continue;
            }
            // « tableaux », « tableau » ; « cellules », « cellule »: one word.
            if (strlen($word) > 3 && preg_match('/[a-z][sx]\z/', $word) === 1) {
                $word = substr($word, 0, -1);
            }
            $words[] = $word;
        }

        return $words;
    }
}
