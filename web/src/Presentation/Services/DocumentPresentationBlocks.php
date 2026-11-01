<?php

declare(strict_types=1);

namespace Presentation\Services;

/**
 * A document's blocks as a client presentation shows them (e25). The Presenter
 * shows text, headings, lists, quotes and media cards: a checklist becomes a
 * list, a table its rows, code a paragraph; what is the team's own — the AI's
 * instructions, actions, grey hints, separators, media held back — stays out.
 * Every block gets its own id, so the same page can be added twice.
 */
final class DocumentPresentationBlocks
{
    /** @return list<array{id:string,type:string,data:array}> */
    public static function from(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $converted = match ((string) ($block['type'] ?? '')) {
                'paragraph', 'header', 'quote' => self::text((string) $block['type'], $data),
                'list' => ($data['style'] ?? '') === 'checklist' ? self::checklist($data) : self::listOf($data),
                'checklist' => self::checklist($data),
                'table' => self::table($data),
                'code' => self::code($data),
                // A link to another page of the team (e19) means nothing to a client.
                'avataworkAsset' => in_array($data['asset_id'] ?? '', [EditorAssetAccess::RESTRICTED, ''], true) || ($data['asset_type'] ?? '') === 'document'
                    ? null
                    : ['type' => 'avataworkAsset', 'data' => $data],
                default => null,
            };

            if ($converted !== null) {
                $out[] = ['id' => 'doc-' . bin2hex(random_bytes(5))] + $converted;
            }
        }

        return $out;
    }

    private static function text(string $type, array $data): ?array
    {
        $text = (string) ($data['text'] ?? '');
        if (trim(strip_tags($text)) === '') {
            return null;
        }

        unset($data['hint']);

        return ['type' => $type, 'data' => ['text' => self::unlink($text)] + $data];
    }

    private static function listOf(array $data): ?array
    {
        return is_array($data['items'] ?? null) && $data['items'] !== []
            ? ['type' => 'list', 'data' => ['style' => ($data['style'] ?? '') === 'ordered' ? 'ordered' : 'unordered', 'meta' => $data['meta'] ?? [], 'items' => self::unlinkItems($data['items'])]]
            : null;
    }

    /** A link into the app (a page, a folder) opens nothing for a client: its words stay. */
    private static function unlink(string $html): string
    {
        return (string) preg_replace('#<a\b[^>]*\bhref="/app/[^"]*"[^>]*>(.*?)</a>#is', '$1', $html);
    }

    private static function unlinkItems(array $items): array
    {
        return array_map(static fn (mixed $item): mixed => is_array($item) ? [
            ...$item,
            'content' => self::unlink((string) ($item['content'] ?? '')),
            'items' => self::unlinkItems(is_array($item['items'] ?? null) ? $item['items'] : []),
        ] : $item, $items);
    }

    private static function checklist(array $data): ?array
    {
        $items = [];
        foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
            $text = is_array($item) ? (string) ($item['text'] ?? $item['content'] ?? '') : '';
            if (trim(strip_tags($text)) !== '') {
                $items[] = ['content' => $text, 'meta' => [], 'items' => []];
            }
        }

        return $items !== [] ? ['type' => 'list', 'data' => ['style' => 'unordered', 'meta' => [], 'items' => $items]] : null;
    }

    private static function table(array $data): ?array
    {
        $items = [];
        foreach (is_array($data['content'] ?? null) ? $data['content'] : [] as $row) {
            $cells = array_filter(array_map(
                static fn (mixed $cell): string => trim(strip_tags((string) (is_scalar($cell) ? $cell : ''))),
                is_array($row) ? $row : []
            ), static fn (string $cell): bool => $cell !== '');
            if ($cells !== []) {
                $items[] = ['content' => htmlspecialchars(implode(' — ', $cells), ENT_QUOTES), 'meta' => [], 'items' => []];
            }
        }

        return $items !== [] ? ['type' => 'list', 'data' => ['style' => 'unordered', 'meta' => [], 'items' => $items]] : null;
    }

    private static function code(array $data): ?array
    {
        $code = trim((string) ($data['code'] ?? ''));

        return $code !== '' ? ['type' => 'paragraph', 'data' => ['text' => nl2br(htmlspecialchars($code, ENT_QUOTES), false)]] : null;
    }
}
