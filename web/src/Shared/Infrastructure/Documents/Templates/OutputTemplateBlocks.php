<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

/**
 * The regions of a template that are rendered a variable number of times.
 *
 *     ${each:line_items} … ${/each:line_items}     once per row
 *     ${if:signed_at}    … ${/if:signed_at}        once when filled
 *     ${unless:signed_at}… ${/unless:signed_at}    once when empty
 *
 * There is one primitive here, not two. A condition is a loop repeated zero or
 * one time — PhpWord says as much in its own code, where deleting a block is
 * cloning it zero times. Everything below counts repetitions; nothing below
 * knows the difference between hiding a clause and listing invoice lines.
 */
final class OutputTemplateBlocks
{
    public const DIRECTIVES = ['each', 'if', 'unless'];

    /** An opening marker, `${each:line_items}`. */
    public const OPEN = '/\$\{\s*(each|if|unless):([a-zA-Z0-9_]+)\s*\}/';

    /** A closing marker, `${/each:line_items}`. */
    public const CLOSE = '/\$\{\s*\/(each|if|unless):([a-zA-Z0-9_]+)\s*\}/';

    /** Either, for readers that only need the token names in order. */
    public const ANY = '/\$\{\s*(\/?)(each|if|unless):([a-zA-Z0-9_]+)\s*\}/';

    /**
     * How many times a block is rendered, from the data at hand.
     *
     * @param array<string,string> $scalars
     * @param array<string,array<int,array<string,string>>> $collections
     */
    public static function count(
        string $directive,
        string $name,
        array $scalars,
        array $collections,
    ): int {
        if ($directive === 'each') {
            return count($collections[$name] ?? []);
        }

        $filled = trim($scalars[$name] ?? '') !== ''
            || ($collections[$name] ?? []) !== [];

        return match ($directive) {
            'if' => $filled ? 1 : 0,
            'unless' => $filled ? 0 : 1,
            default => 0,
        };
    }

    /**
     * The first block in $text, with the offsets needed to splice it.
     *
     * @return null|array{directive:string,name:string,start:int,innerStart:int,innerEnd:int,end:int}
     */
    public static function first(string $text, int $offset = 0): ?array
    {
        if (!preg_match(self::OPEN, $text, $open, PREG_OFFSET_CAPTURE, $offset)) {
            return null;
        }

        $directive = $open[1][0];
        $name = $open[2][0];
        $start = (int) $open[0][1];
        $innerStart = $start + strlen($open[0][0]);

        $closing = sprintf(
            '/\$\{\s*\/%s:%s\s*\}/',
            preg_quote($directive, '/'),
            preg_quote($name, '/')
        );

        if (!preg_match($closing, $text, $close, PREG_OFFSET_CAPTURE, $innerStart)) {
            return null;
        }

        return [
            'directive' => $directive,
            'name' => $name,
            'start' => $start,
            'innerStart' => $innerStart,
            'innerEnd' => (int) $close[0][1],
            'end' => (int) $close[0][1] + strlen($close[0][0]),
        ];
    }

    /**
     * Reads block markers out of a piece of text, in the order they appear.
     *
     * @return array<int,string> `each:line_items`, `/each:line_items`, …
     */
    public static function markers(string $text): array
    {
        if (!preg_match_all(self::ANY, $text, $matches, PREG_SET_ORDER)) {
            return [];
        }

        return array_map(
            static fn(array $match): string => $match[1] . $match[2] . ':' . $match[3],
            $matches
        );
    }

    /**
     * Checks a document's markers, in document order, and says what is wrong.
     *
     * Only one level is supported on purpose. A nested block is refused rather
     * than rendered approximately: a template that quietly produces a wrong
     * contract is worse than a template that will not upload.
     *
     * @param array<int,string> $markers
     * @return array{
     *     blocks: array<int,array{directive:string,name:string}>,
     *     problem: null|UnreadableOutputTemplateReason
     * }
     */
    public static function inspect(array $markers): array
    {
        $blocks = [];
        $open = null;

        foreach ($markers as $marker) {
            $closing = str_starts_with($marker, '/');
            [$directive, $name] = explode(':', ltrim($marker, '/'), 2);

            if (!$closing) {
                if ($open !== null) {
                    return ['blocks' => $blocks, 'problem' => UnreadableOutputTemplateReason::NESTED_BLOCK];
                }

                $open = $directive . ':' . $name;
                $blocks[] = ['directive' => $directive, 'name' => $name];
                continue;
            }

            if ($open !== $directive . ':' . $name) {
                return ['blocks' => $blocks, 'problem' => UnreadableOutputTemplateReason::UNBALANCED_BLOCK];
            }

            $open = null;
        }

        return [
            'blocks' => $blocks,
            'problem' => $open === null ? null : UnreadableOutputTemplateReason::UNBALANCED_BLOCK,
        ];
    }
}
