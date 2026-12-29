<?php

declare(strict_types=1);

namespace Agent\Infrastructure;

use stdClass;

/**
 * The desktop agents speak to Claude, with its tool of the screen. Another model gets the same gestures as plain
 * tools, and its answer comes back in the words the agent knows: nothing to install again on the workstations.
 *
 * Gemini gives its positions on a grid of 1000 by 1000, whatever the size of the picture: they are turned into pixels
 * here, and back when the thread is sent again. One instance serves one request and its answer.
 */
final class ScreenMessages
{
    private const GRID = 1000;
    private const POINTS = ['coordinate', 'start_coordinate', 'identifiant', 'mot_de_passe'];

    /** Width and height of the last picture sent, when the positions go by the grid. */
    private ?int $width = null;
    private ?int $height = null;
    /** The answer is an object that holds a position in pixels (`x`, `y`), not a gesture. */
    private bool $placed = false;

    public function __construct(private string $provider, private string $model)
    {
    }

    public function request(stdClass $asked): stdClass
    {
        $grid = str_contains($this->model, 'gemini');
        $schema = $asked->output_config->format->schema ?? null;
        $this->placed = ($schema->properties->x->type ?? null) === 'integer';
        if ($grid) {
            [$this->width, $this->height] = self::lastPicture($asked->messages) ?? [null, null];
            $asked->system = ($asked->system ?? '') . $this->gridNote();
        }
        $tools = [];
        foreach ($asked->tools ?? [] as $tool) {
            array_push($tools, ...str_starts_with((string) ($tool->type ?? ''), 'computer_toolset_') ? $this->gestures($tool) : [$tool]);
        }
        if ($tools !== []) {
            $asked->tools = $tools;
        }
        foreach ($asked->messages as $message) {
            foreach (is_array($message->content) ? $message->content : [] as $block) {
                unset($block->toolset_name);
                if (($block->type ?? '') === 'tool_use') {
                    $block->input = $this->moved($block->input ?? new stdClass(), false);
                }
                if ($this->provider === 'openai') {
                    // Else it is made smaller, and the positions no longer fall where they should.
                    foreach ([$block, ...is_array($block->content ?? null) ? $block->content : []] as $part) {
                        if (($part->type ?? '') === 'image') {
                            $part->detail = 'original';
                        }
                    }
                }
            }
        }
        // Claude's own: its cache is asked for, the others keep theirs by themselves.
        unset($asked->cache_control, $asked->thinking);
        if ($this->provider === 'openrouter') {
            $asked->provider = (object) ['data_collection' => 'deny'];
        }

        return $asked;
    }

    public function answer(string $body): string
    {
        $answer = json_decode($body);
        if (!is_array($answer->content ?? null)) {
            return $body;
        }
        foreach ($answer->content as $block) {
            if (($block->type ?? '') === 'tool_use') {
                $block->input = $this->moved($block->input ?? new stdClass(), true);
            }
            if (($block->type ?? '') === 'text') {
                $block->text = $this->said((string) $block->text);
            }
        }

        return json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function gridNote(): string
    {
        return "\n\nPositions : toute position (coordinate, start_coordinate, region, x, y, x2, y2, identifiant, mot_de_passe) se donne sur une grille de 0 à 1000,"
            . ' de gauche à droite puis de haut en bas de la capture, dans l’ordre [x, y], jamais en pixels. Les pourcentages demandés restent des pourcentages.';
    }

    /** An object asked for, bare: some models wrap it as code. */
    private function said(string $text): string
    {
        if (preg_match('/\A\s*```(?:json)?\s*(\{.*\})\s*```\s*\z/s', $text, $bare) === 1) {
            $text = $bare[1];
        }
        $said = $this->placed && $this->width !== null ? json_decode($text) : null;
        if (!$said instanceof stdClass) {
            return $text;
        }
        foreach (['x' => $this->width, 'x2' => $this->width, 'y' => $this->height, 'y2' => $this->height] as $key => $size) {
            if (is_numeric($said->{$key} ?? null)) {
                $said->{$key} = self::pixel((float) $said->{$key}, (int) $size);
            }
        }

        return json_encode($said, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** The positions of a gesture, from the grid to the pixels (`$back`) or the other way. */
    private function moved(stdClass $input, bool $back): stdClass
    {
        foreach ([...self::POINTS, 'region'] as $key) {
            if ($back && is_array($input->{$key} ?? null)) {
                // The agent reads whole numbers only.
                $input->{$key} = array_map(static fn(mixed $v): int => (int) round((float) $v), $input->{$key});
            }
            if ($this->width === null || !is_array($input->{$key} ?? null)) {
                continue;
            }
            foreach ($input->{$key} as $i => $value) {
                $size = (int) ($i % 2 === 0 ? $this->width : $this->height);
                $input->{$key}[$i] = $back ? self::pixel((float) $value, $size) : (int) round((float) $value / $size * self::GRID);
            }
        }

        return $input;
    }

    private static function pixel(float $value, int $size): int
    {
        return max(0, min($size - 1, (int) round($value / self::GRID * $size)));
    }

    /**
     * @param array<mixed> $messages
     * @return array{int,int}|null
     */
    private static function lastPicture(array $messages): ?array
    {
        foreach (array_reverse($messages) as $message) {
            foreach (array_reverse(is_array($message->content) ? $message->content : []) as $block) {
                foreach (array_reverse([$block, ...is_array($block->content ?? null) ? $block->content : []]) as $part) {
                    $size = ($part->type ?? '') === 'image' ? @getimagesizefromstring((string) base64_decode((string) ($part->source->data ?? ''), true)) : false;
                    if ($size !== false) {
                        return [$size[0], $size[1]];
                    }
                }
            }
        }

        return null;
    }

    /** @return list<stdClass> The gestures the agent can make (`outil`, agent/src/explorer.rs), those it turned off left out. */
    private function gestures(stdClass $toolset): array
    {
        $where = $this->width === null ? '[x, y] en pixels de la capture' : '[x, y] sur la grille de 0 à 1000';
        $list = static fn(int $size, string $what): array => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => $size, 'maxItems' => $size, 'description' => $what];
        $point = $list(2, $where);
        $text = static fn(string $what): array => ['type' => 'string', 'description' => $what];
        $whole = static fn(string $what): array => ['type' => 'integer', 'description' => $what];
        $all = [
            'screenshot' => ['Prend une capture de l’écran.', [], []],
            'left_click' => ['Clique à cette position.', ['coordinate' => $point], ['coordinate']],
            'double_click' => ['Double-clique à cette position.', ['coordinate' => $point], ['coordinate']],
            'triple_click' => ['Clique trois fois à cette position, pour sélectionner une ligne ou tout un champ.', ['coordinate' => $point], ['coordinate']],
            'right_click' => ['Clic droit à cette position.', ['coordinate' => $point], ['coordinate']],
            'mouse_move' => ['Déplace la souris sans cliquer.', ['coordinate' => $point], ['coordinate']],
            'left_click_drag' => ['Glisse du premier point au second, bouton gauche enfoncé.', ['start_coordinate' => $point, 'coordinate' => $point], ['start_coordinate', 'coordinate']],
            'scroll' => ['Fait défiler à cette position.', ['coordinate' => $point, 'scroll_direction' => ['type' => 'string', 'enum' => ['up', 'down', 'left', 'right']], 'scroll_amount' => $whole('Nombre de crans, 3 d’ordinaire.')], ['coordinate', 'scroll_direction', 'scroll_amount']],
            'type' => ['Tape ce texte là où est le curseur de saisie.', ['text' => $text('Le texte à taper.')], ['text']],
            'key' => ['Appuie sur une touche ou un raccourci.', ['text' => $text('La touche ou le raccourci, comme Return, Tab, Escape, Down, ctrl+s.'), 'repeat' => $whole('Nombre de fois, 1 d’ordinaire.')], ['text']],
            'wait' => ['Attend, par exemple la fin d’un chargement.', ['duration' => ['type' => 'number', 'description' => 'En secondes, 10 au plus.']], ['duration']],
            'zoom' => ['Montre une zone de l’écran à sa taille réelle.', ['region' => $list(4, 'Coins haut gauche et bas droit, [x0, y0, x1, y1], ' . substr($where, 7))], ['region']],
            'cursor_position' => ['Donne la position de la souris.', [], []],
        ];
        $tools = [];
        foreach ($all as $name => [$what, $properties, $required]) {
            if (($toolset->configs->{$name}->enabled ?? true) === true) {
                $tools[] = (object) ['name' => $name, 'description' => $what, 'input_schema' => (object) ['type' => 'object', 'properties' => (object) $properties, 'required' => $required, 'additionalProperties' => false]];
            }
        }

        return $tools;
    }
}
