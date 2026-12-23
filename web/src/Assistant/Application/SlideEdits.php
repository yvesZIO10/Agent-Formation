<?php

declare(strict_types=1);

namespace Assistant\Application;

use RuntimeException;
use stdClass;

/**
 * What the assistant does to the slides themselves: their order, their layout, their look, their notes. A slide is one
 * piece of the text and one slide of the design, always moved together.
 *
 * The drawing belongs to the editor (`slide-deck.js`). What is not drawn yet is left to it in the design: a slide with
 * a `text` and no elements is drawn from this text, a `relayout` is the layout to give the slide when it is read, and
 * `looks` are the place and the colors to give then to its parts.
 */
final class SlideEdits
{
    /** Those of `SLIDE_THEMES` and `ALL_LAYOUT_KEYS`, in slide-deck.js. « blank » would drop the text of a slide. */
    private const THEMES = ['minimal' => 'clair', 'editorial' => 'crème', 'dark' => 'sombre', 'executive' => 'bleu marine', 'sage' => 'vert'];
    private const LAYOUTS = ['title', 'title-body', 'bullets', 'two-columns', 'image-caption'];
    private const WIDTH = 1280;
    private const HEIGHT = 720;
    private const MAX_SLIDES = 200;
    private const MAX_NOTES = 5000;
    /** The parts of a slide named without an id, as in `drawSlide`: the slots or the type they stand for. */
    private const PARTS = ['title' => ['title', 'heading'], 'body' => ['body', 'subtitle', 'col-left', 'caption'], 'image' => 'image', 'table' => 'table'];
    /** The elements of a slide shown to the assistant: a diagram can have a hundred. */
    private const MAX_SHOWN = 16;

    /** @return array<string,mixed> */
    public static function schema(): array
    {
        $number = static fn(string $about): array => ['type' => 'integer', 'description' => $about];

        return [
            'type' => 'object',
            'properties' => [
                'theme' => ['type' => 'string', 'enum' => array_keys(self::THEMES), 'description' => 'Thème de toute la présentation : minimal (clair), editorial (crème, titres à empattements), dark (sombre), executive (clair, bleu marine), sage (clair, vert).'],
                'operations' => [
                    'type' => 'array',
                    'description' => 'Les changements, faits ensemble ou pas du tout. Tous les numéros sont ceux de la liste AVANT cet appel.',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'action' => ['type' => 'string', 'enum' => ['add', 'update', 'move', 'duplicate', 'delete']],
                            'slide' => $number('Numéro de la diapositive visée (sauf « add »).'),
                            'title' => ['type' => 'string', 'description' => 'Titre actuel de la diapositive visée, tel que dans la liste : il évite de se tromper de diapositive.'],
                            'after' => $number('« add », « move », « duplicate » : la placer après la diapositive de ce numéro ; 0 pour la mettre en premier. Sans lui, « add » ajoute à la fin.'),
                            'content_markdown' => ['type' => 'string', 'description' => '« add », « update » : tout le texte de la diapositive, titre « # » compris. Peu de texte, des listes courtes.'],
                            'layout' => ['type' => 'string', 'enum' => self::LAYOUTS, 'description' => 'Mise en page : title (ouverture), title-body, bullets, two-columns, image-caption.'],
                            'background' => ['type' => 'string', 'description' => 'Couleur de fond « #rrggbb » ; vide pour revenir à celle du thème.'],
                            'notes' => ['type' => 'string', 'description' => "Notes de l'orateur, qui remplacent les précédentes. Jamais montrées sur la diapositive."],
                            'elements' => [
                                'type' => 'array',
                                'description' => '« update » : déplacer, redimensionner ou recolorer des éléments. La diapositive fait 1280 × 720.',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'id' => ['type' => 'string', 'description' => "L'identifiant de l'élément dans la liste, ou title, body, image, table : le titre, le texte, l'image ou le tableau de la diapositive, même quand la liste n'en montre pas les éléments."],
                                        'x' => ['type' => 'number'],
                                        'y' => ['type' => 'number'],
                                        'w' => ['type' => 'number'],
                                        'h' => ['type' => 'number'],
                                        'font_size' => ['type' => 'number', 'description' => 'De 12 à 140.'],
                                        'color' => ['type' => 'string', 'description' => 'Couleur du texte ou du trait, « #rrggbb » ; vide pour celle du thème.'],
                                        'background' => ['type' => 'string', 'description' => 'Fond du bloc, « #rrggbb » ; vide pour aucun.'],
                                        'align' => ['type' => 'string', 'enum' => ['left', 'center', 'right']],
                                    ],
                                    'required' => ['id'],
                                ],
                            ],
                        ],
                        'required' => ['action'],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array{text: string, deck: string, summary: string, slide: ?int} `slide`: the number of the one to show
     */
    public static function apply(string $markdown, ?string $deck, array $input): array
    {
        $design = self::decode($deck);
        $all = self::pair($markdown, $design);
        $numbered = $all;
        $done = [];
        $shown = null;
        /** @var array<int,stdClass> $tails The last one placed after each slide: two placed at the same spot keep their order. */
        $tails = [];
        $place = static function (stdClass $slide, int $after) use (&$all, &$tails, $numbered): void {
            if ($after < 0 || $after > count($numbered)) {
                throw new RuntimeException("Il n'y a pas de diapositive {$after} : la présentation en a " . count($numbered) . '.');
            }
            $anchor = $tails[$after] ?? $numbered[$after - 1] ?? null;
            $at = $anchor === null ? 0 : (int) array_search($anchor, $all, true) + 1;
            array_splice($all, $at, 0, [$slide]);
            $tails[$after] = $slide;
        };

        $theme = $input['theme'] ?? null;
        if ($theme !== null && $theme !== '') {
            if (!is_string($theme) || !isset(self::THEMES[$theme])) {
                throw new RuntimeException('Thème inconnu. Thèmes : ' . implode(', ', array_keys(self::THEMES)) . '.');
            }
            $design->theme = $theme;
            $done[] = 'thème ' . self::THEMES[$theme];
        }

        foreach (is_array($input['operations'] ?? null) ? $input['operations'] : [] as $op) {
            $op = is_array($op) ? $op : [];
            $action = $op['action'] ?? null;
            if ($action === 'add') {
                $texts = SlideDeck::slides(self::content($op));
                foreach ($texts as $text) {
                    $slide = self::slide($text, null);
                    self::dress($slide, $op);
                    if (is_numeric($op['after'] ?? null)) {
                        $place($slide, (int) $op['after']);
                    } else {
                        $all[] = $slide;
                    }
                    $shown ??= $slide;
                }
                $done[] = count($texts) > 1 ? count($texts) . ' diapositives ajoutées' : 'diapositive ajoutée';
                continue;
            }
            [$target, $number] = self::target($numbered, $op);
            if ($target->gone) {
                throw new RuntimeException("La diapositive {$number} est supprimée dans la même demande.");
            }
            switch ($action) {
                case 'update':
                    if (is_string($op['content_markdown'] ?? null) && trim($op['content_markdown']) !== '') {
                        $texts = SlideDeck::slides(self::content($op));
                        $target->text = $texts[0];
                        if (isset($target->design->text)) {
                            $target->design->text = $texts[0];
                        }
                        // More than one slide was written: the others follow it.
                        foreach (array_slice($texts, 1) as $text) {
                            $place(self::slide($text, null), $number);
                        }
                    }
                    self::dress($target, $op);
                    self::arrange($target, $op, $number);
                    $shown ??= $target;
                    $done[] = "diapositive {$number} modifiée";
                    break;
                case 'move':
                    if (!is_numeric($op['after'] ?? null)) {
                        throw new RuntimeException('« after » est requis pour déplacer une diapositive.');
                    }
                    if ((int) $op['after'] !== $number) {
                        $tails = array_filter($tails, static fn(stdClass $s): bool => $s !== $target);
                        array_splice($all, (int) array_search($target, $all, true), 1);
                        $place($target, (int) $op['after']);
                    }
                    $shown ??= $target;
                    $done[] = "diapositive {$number} déplacée";
                    break;
                case 'duplicate':
                    $copy = self::slide($target->text, $target->design === null ? null : self::copy($target->design));
                    $place($copy, is_numeric($op['after'] ?? null) ? (int) $op['after'] : $number);
                    $shown ??= $copy;
                    $done[] = "diapositive {$number} dupliquée";
                    break;
                case 'delete':
                    $target->gone = true;
                    $done[] = "diapositive {$number} supprimée";
                    break;
                default:
                    throw new RuntimeException('Action inconnue. Actions : add, update, move, duplicate, delete.');
            }
        }
        if ($done === []) {
            throw new RuntimeException('Rien à changer : donne un thème ou au moins une opération.');
        }

        $kept = array_values(array_filter($all, static fn(stdClass $s): bool => !$s->gone));
        if ($kept === []) {
            throw new RuntimeException('Une présentation garde au moins une diapositive.');
        }
        if (count($kept) > self::MAX_SLIDES) {
            throw new RuntimeException('Une présentation a au plus ' . self::MAX_SLIDES . ' diapositives.');
        }
        $at = $shown === null ? false : array_search($shown, $kept, true);

        return [
            'text' => implode("\n\n---\n\n", array_filter(array_map(static fn(stdClass $s): string => $s->text, $kept), static fn(string $t): bool => $t !== '')),
            'deck' => self::encode($design, $kept),
            'summary' => mb_convert_case(mb_substr($done[0], 0, 1), MB_CASE_UPPER) . mb_substr(implode(', ', array_slice($done, 0, 6)), 1) . (count($done) > 6 ? '…' : ''),
            'slide' => $at === false ? null : $at + 1,
        ];
    }

    /** The slides as the assistant names them: number, title, layout, look, notes, and the elements it can move. */
    public static function outline(string $markdown, ?string $deck): string
    {
        $design = self::decode($deck);
        $lines = ['Thème : ' . (is_string($design->theme ?? null) ? $design->theme : 'minimal')];
        foreach (self::pair($markdown, $design) as $i => $slide) {
            $d = $slide->design;
            $title = self::title($slide);
            $line = ($i + 1) . '. ' . ($title !== '' ? $title : '(sans titre)');
            $drawn = isset($d->elements) && !isset($d->relayout);
            $layout = $d->relayout ?? ($drawn ? $d->layout ?? null : null);
            $line .= is_string($layout) ? " — {$layout}" : '';
            $line .= is_string($d->bg ?? null) && $d->bg !== '' ? ", fond {$d->bg}" : '';
            $line .= $slide->text === '' ? ', vide' : '';
            $lines[] = $line;
            if (is_string($d->notes ?? null) && trim($d->notes) !== '') {
                $lines[] = '   notes : ' . self::excerpt($d->notes, 300);
            }
            $elements = $drawn && is_array($d->elements) ? array_values(array_filter($d->elements, 'is_object')) : [];
            foreach (array_slice($elements, 0, self::MAX_SHOWN) as $el) {
                $lines[] = '   ' . self::element($el);
            }
            if (count($elements) > self::MAX_SHOWN) {
                $lines[] = '   + ' . (count($elements) - self::MAX_SHOWN) . ' autres éléments';
            }
        }

        return implode("\n", $lines);
    }

    private static function decode(?string $deck): stdClass
    {
        // Objects stay objects: an empty one read as an array would be written back as `[]`.
        $design = $deck === null ? null : json_decode($deck);
        if (!$design instanceof stdClass || !is_array($design->slides ?? null)) {
            // No design yet: every slide is drawn from its text.
            return (object) ['version' => 1, 'theme' => 'minimal', 'slides' => [], 'md' => ''];
        }
        $design->slides = array_values(array_filter($design->slides, 'is_object'));

        return $design;
    }

    /** @param list<stdClass> $slides */
    private static function encode(stdClass $design, array $slides): string
    {
        $design->slides = array_map(static fn(stdClass $s): stdClass => $s->design ?? self::undrawn($s->text), $slides);
        // The print of the whole text is the editor's: an empty one tells it to compare slide by slide. A design saved
        // before the prints existed has none, and the editor compares it another way.
        $signed = is_string($design->md ?? null);
        unset($design->md);
        if ($signed) {
            $design->md = '';
        }
        $json = json_encode($design, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return str_replace('-->', '--\u003e', $json);
    }

    /**
     * The pieces of the text with their design. The text may have been edited alone since the design was drawn: a slide
     * is found by its title, else by its place.
     *
     * ponytail: a new slide without a title written by hand before another one without a title takes its design; compare
     * the prints of slide-deck.js here if it happens.
     *
     * @return list<stdClass>
     */
    private static function pair(string $markdown, stdClass $design): array
    {
        $signed = is_string($design->md ?? null);
        $free = [];
        $empty = [];
        foreach ($design->slides as $i => $d) {
            if (isset($d->text) || ($signed ? isset($d->md) : self::says($d))) {
                $free[$i] = self::key(self::title(self::slide((string) ($d->text ?? ''), $d)));
            } else {
                $empty[] = $i;
            }
        }
        $slides = array_map(static fn(string $text): stdClass => self::slide($text, null), SlideDeck::slides($markdown));
        $keys = array_map(static fn(stdClass $s): string => self::key(self::title($s)), $slides);
        $from = [];
        foreach ($keys as $j => $key) {
            $i = $key === '' ? false : array_search($key, $free, true);
            if ($i !== false) {
                $from[$j] = $i;
                unset($free[$i]);
            }
        }
        $taken = array_flip($from);
        // The others by their place: first with one that has a title when it has one, then with any that is left.
        foreach ([true, false] as $alike) {
            $last = -1;
            foreach ($keys as $j => $key) {
                // The next slides of the design, up to one that has its text already.
                for ($i = $last + 1; !isset($from[$j]) && isset($design->slides[$i]) && !isset($taken[$i]); $i++) {
                    if (isset($free[$i]) && (!$alike || ($key === '') === ($free[$i] === ''))) {
                        $from[$j] = $i;
                        $taken[$i] = $j;
                    }
                }
                $last = $from[$j] ?? $last;
            }
        }
        foreach ($from as $j => $i) {
            $slides[$j]->design = $design->slides[$i];
            $slides[$j]->from = $i;
        }
        // The text cannot show an empty slide: it stays after the one it follows.
        foreach ($empty as $i) {
            $slide = self::slide('', $design->slides[$i]);
            $slide->from = $i;
            $before = array_filter($slides, static fn(stdClass $s): bool => $s->from < $i && $s->from >= 0);
            $nearest = $before === [] ? -1 : max(array_map(static fn(stdClass $s): int => $s->from, $before));
            $at = 0;
            foreach ($slides as $j => $s) {
                $at = $s->from >= 0 && $s->from === $nearest ? $j + 1 : $at;
            }
            array_splice($slides, $at, 0, [$slide]);
        }

        return $slides;
    }

    /** A slide: its text, its design or null when it has none yet, its rank in the design (-1), and whether it is deleted. */
    private static function slide(string $text, ?stdClass $design): stdClass
    {
        return (object) ['text' => trim($text), 'design' => $design, 'from' => -1, 'gone' => false];
    }

    private static function undrawn(string $text): stdClass
    {
        return (object) ['id' => 'sld_' . bin2hex(random_bytes(6)), 'layout' => 'blank', 'bg' => null, 'notes' => '', 'text' => $text];
    }

    /**
     * @param list<stdClass> $slides
     * @param array<string,mixed> $op
     * @return array{0: stdClass, 1: int}
     */
    private static function target(array $slides, array $op): array
    {
        $number = is_numeric($op['slide'] ?? null) ? (int) $op['slide'] : 0;
        $title = self::key(is_string($op['title'] ?? null) ? $op['title'] : '');
        $titles = array_map(static fn(stdClass $s): string => self::title($s), $slides);
        if ($title !== '' && self::key($titles[$number - 1] ?? '') !== $title) {
            // Someone may have moved the slides since: its title finds it, if it is the only one.
            $same = array_keys(array_map(self::key(...), $titles), $title, true);
            $number = count($same) === 1 ? $same[0] + 1 : 0;
        }
        if (!isset($slides[$number - 1])) {
            throw new RuntimeException('Diapositive introuvable. Les diapositives actuelles : '
                . implode(' ; ', array_map(static fn(string $t, int $i): string => ($i + 1) . '. ' . ($t !== '' ? $t : '(sans titre)'), $titles, array_keys($titles))));
        }

        return [$slides[$number - 1], $number];
    }

    /** @param array<string,mixed> $op */
    private static function content(array $op): string
    {
        [$text] = SlideDeck::split(is_string($op['content_markdown'] ?? null) ? $op['content_markdown'] : '');
        // The assistant thinks in sections: the title of a slide is a level-1 title.
        $text = trim((string) preg_replace('/\A\s*##\s/', '# ', $text));
        if (SlideDeck::slides($text) === []) {
            throw new RuntimeException('« content_markdown » est requis : le texte de la diapositive, titre compris.');
        }

        return $text;
    }

    /**
     * The layout, the background and the notes.
     *
     * @param array<string,mixed> $op
     */
    private static function dress(stdClass $slide, array $op): void
    {
        $change = [];
        if (is_string($op['layout'] ?? null) && $op['layout'] !== '') {
            if (!in_array($op['layout'], self::LAYOUTS, true)) {
                throw new RuntimeException('Mise en page inconnue. Mises en page : ' . implode(', ', self::LAYOUTS) . '.');
            }
            $change['relayout'] = $op['layout'];
        }
        if (array_key_exists('background', $op) && is_string($op['background'])) {
            $change['bg'] = self::color($op['background']);
        }
        if (is_string($op['notes'] ?? null)) {
            $change['notes'] = mb_substr(trim($op['notes']), 0, self::MAX_NOTES);
        }
        if ($change === []) {
            return;
        }
        $slide->design ??= self::undrawn($slide->text);
        foreach ($change as $key => $value) {
            $slide->design->{$key} = $value;
        }
    }

    /**
     * The place, the size and the colors of its elements. Their text is the one of the slide.
     *
     * @param array<string,mixed> $op
     */
    private static function arrange(stdClass $slide, array $op, int $number): void
    {
        foreach (is_array($op['elements'] ?? null) ? $op['elements'] : [] as $wanted) {
            $id = is_array($wanted) ? (string) ($wanted['id'] ?? '') : '';
            $part = self::PARTS[$id] ?? null;
            if ($slide->design === null || !isset($slide->design->elements) || isset($slide->design->relayout)) {
                if ($part === null) {
                    throw new RuntimeException("Les éléments de la diapositive {$number} vont être redessinés : désigne-les par title, body, image ou table.");
                }
                $slide->design ??= self::undrawn($slide->text);
                $look = self::look(is_string($part) ? $part : 'text', $wanted);
                $slide->design->looks = [...($slide->design->looks ?? []), (object) (['on' => $id] + $look)];
                continue;
            }
            $found = array_values(array_filter($slide->design->elements, static fn(mixed $el): bool => $el instanceof stdClass && match (true) {
                $part === null => $id !== '' && ($el->id ?? null) === $id,
                is_string($part) => ($el->type ?? 'text') === $part,
                default => in_array($el->slot ?? null, $part, true),
            }));
            if ($found === []) {
                throw new RuntimeException("La diapositive {$number} n'a pas d'élément « {$id} ».");
            }
            foreach (self::look((string) ($found[0]->type ?? 'text'), $wanted) as $key => $value) {
                $found[0]->{$key} = $value;
            }
        }
    }

    /**
     * What is asked of an element, in the words of the design.
     *
     * @param array<string,mixed> $wanted
     * @return array<string,mixed>
     */
    private static function look(string $type, array $wanted): array
    {
        $look = [];
        foreach (['x' => self::WIDTH, 'y' => self::HEIGHT, 'w' => self::WIDTH, 'h' => self::HEIGHT] as $key => $max) {
            if (is_numeric($wanted[$key] ?? null) && $type !== 'connector') {
                $look[$key] = (int) round(max($key === 'w' || $key === 'h' ? 12 : 0, min($max, (float) $wanted[$key])));
            }
        }
        if (is_numeric($wanted['font_size'] ?? null) && in_array($type, ['text', 'shape', 'table'], true)) {
            $look['fontSize'] = (int) round(max(12, min(140, (float) $wanted['font_size'])));
        }
        if (is_string($wanted['color'] ?? null) && in_array($type, ['text', 'shape', 'icon', 'connector', 'freehand'], true)) {
            $look[['shape' => 'textColor', 'connector' => 'stroke', 'freehand' => 'stroke'][$type] ?? 'color'] = self::color($wanted['color']);
        }
        if (is_string($wanted['background'] ?? null) && in_array($type, ['text', 'shape'], true)) {
            $color = self::color($wanted['background']);
            $look[$type === 'shape' ? 'fill' : 'bgColor'] = $color ?? ($type === 'shape' ? 'transparent' : null);
        }
        if ($type === 'text' && in_array($wanted['align'] ?? null, ['left', 'center', 'right'], true)) {
            $look['align'] = $wanted['align'];
        }

        return $look;
    }

    private static function color(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/\A#(?:[0-9a-f]{3}|[0-9a-f]{6})\z/i', $value) !== 1) {
            throw new RuntimeException("Couleur refusée : « {$value} ». Écris-la « #rrggbb ».");
        }

        return strtolower($value);
    }

    /** A copy with ids of its own: an element, a group or an arrow of the copy never points to the original. */
    private static function copy(stdClass $design): stdClass
    {
        $ids = [];
        foreach (is_array($design->elements ?? null) ? $design->elements : [] as $el) {
            foreach (['id', 'groupId', 'subGroupId'] as $key) {
                if (is_string($el->{$key} ?? null) && $el->{$key} !== '') {
                    $ids[$el->{$key}] ??= strtok($el->{$key}, '_') . '_' . bin2hex(random_bytes(6));
                }
            }
        }
        /** @var stdClass $copy */
        $copy = json_decode((string) json_encode($design, JSON_THROW_ON_ERROR));
        $copy->id = 'sld_' . bin2hex(random_bytes(6));
        foreach (is_array($copy->elements ?? null) ? $copy->elements : [] as $el) {
            foreach (['id', 'groupId', 'subGroupId', 'fromId', 'toId'] as $key) {
                if (is_string($el->{$key} ?? null)) {
                    $el->{$key} = $ids[$el->{$key}] ?? null;
                }
            }
        }

        return $copy;
    }

    /** Whether the text of the presentation shows this slide. */
    private static function says(stdClass $design): bool
    {
        foreach (is_array($design->elements ?? null) ? $design->elements : [] as $el) {
            if (!in_array($el->type ?? 'text', ['text', 'image'], true) || self::plain((string) ($el->html ?? $el->src ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function title(stdClass $slide): string
    {
        if ($slide->text !== '') {
            return preg_match('/\A#{1,3}\s+(.+?)\s*#*\s*(?:\n|\z)/', $slide->text, $m) === 1 ? self::plain((string) preg_replace('/[*_`~\\\\]+/', '', $m[1])) : '';
        }
        $texts = array_filter(is_array($slide->design->elements ?? null) ? $slide->design->elements : [], static fn(mixed $el): bool => $el instanceof stdClass
            && ($el->type ?? 'text') === 'text' && self::plain((string) ($el->html ?? '')) !== ''
            && (in_array($el->slot ?? null, ['title', 'heading'], true) || ($el->fontSize ?? 0) >= 40));
        usort($texts, static fn(stdClass $a, stdClass $b): int => ($a->y ?? 0) <=> ($b->y ?? 0));

        return $texts === [] ? '' : self::plain((string) preg_replace('/<\/p>.*\z/s', '', (string) $texts[0]->html));
    }

    private static function key(string $title): string
    {
        return mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $title));
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode((string) preg_replace('/<[^>]+>/', ' ', $html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function excerpt(string $text, int $max): string
    {
        $text = self::plain($text);

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
    }

    private static function element(stdClass $el): string
    {
        $type = (string) ($el->type ?? 'text');
        $names = ['text' => 'texte', 'image' => 'image', 'shape' => 'forme', 'icon' => 'icône', 'connector' => 'flèche', 'table' => 'tableau', 'visual' => 'schéma', 'freehand' => 'dessin'];
        $line = '- ' . ($el->id ?? '?') . ' ' . ($names[$type] ?? $type);
        if ($type !== 'connector') {
            $line .= sprintf(' x%d y%d %d×%d', $el->x ?? 0, $el->y ?? 0, $el->w ?? 0, $el->h ?? 0);
        }
        $line .= isset($el->fontSize) ? " {$el->fontSize}px" : '';
        $color = $el->color ?? $el->textColor ?? $el->stroke ?? null;
        $line .= is_string($color) ? " {$color}" : '';
        $fill = $el->bgColor ?? $el->fill ?? null;
        $line .= is_string($fill) ? " fond {$fill}" : '';
        $said = self::excerpt((string) ($el->html ?? $el->text ?? $el->alt ?? ''), 60);

        return $line . ($said !== '' ? " « {$said} »" : '');
    }
}
