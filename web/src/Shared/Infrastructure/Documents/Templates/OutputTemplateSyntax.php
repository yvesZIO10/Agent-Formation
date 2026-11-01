<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

/**
 * The token syntax an output template is written in.
 *
 * Every renderer used to inline its own copy of these patterns. They must stay
 * identical, and identical to what {@see OutputTemplateInventory} reports: a
 * field the inventory announces is a field the renderer will fill, and a field
 * it stays silent about is one the renderer would have dropped.
 *
 *     ${client_name}                 ${signed_at | date:long}
 *     ${line_items.amount}           ${line_items.amount | currency:EUR}
 *
 * Whitespace around the name is tolerated everywhere, because an author typing
 * into Word cannot see whether they left one.
 */
final class OutputTemplateSyntax
{
    /** Everything after the name: the pipes and their arguments. */
    private const FILTERS = '((?:\|[^{}]*?)?)';

    /** A single value. */
    public const SCALAR = '/\$\{\s*([a-zA-Z0-9_]+)\s*' . self::FILTERS . '\s*\}/';

    /** A repeated row's cell. */
    public const COLLECTION = '/\$\{\s*([a-zA-Z0-9_]+)\.([a-zA-Z0-9_]+)\s*' . self::FILTERS . '\s*\}/';

    /** The cells of one named collection, for renderers filling a row. */
    public static function columnsOf(string $collection): string
    {
        return '/\$\{\s*' . preg_quote($collection, '/')
            . '\.([a-zA-Z0-9_]+)\s*' . self::FILTERS . '\s*\}/';
    }

    /**
     * Splits the raw text between the accolades into a field name and the
     * filters that follow it. Used where a library hands back the whole token,
     * as PhpWord does for DOCX.
     *
     * @return array{0:string,1:string} The name, then the filter spec.
     */
    public static function split(string $raw): array
    {
        $pipe = strpos($raw, '|');

        return $pipe === false
            ? [trim($raw), '']
            : [trim(substr($raw, 0, $pipe)), substr($raw, $pipe)];
    }
}
