<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use JsonSerializable;
use Override;

/**
 * Class Preferences
 *
 * Represents the set of user preferences
 *
 * Implements JsonSerializable for easy conversion to JSON.
 */
class Preferences implements JsonSerializable
{
    /**
     * Upper bound for the user-defined chat instructions. Long enough for a
     * paragraph or two of guidance, short enough that it cannot crowd out the
     * assistant's own instructions in the system prompt.
     */
    public const MAX_INSTRUCTIONS_LENGTH = 2000;

    /**
     * Upper bound for the name the assistant should address the user by.
     */
    public const MAX_PREFERRED_NAME_LENGTH = 64;

    /**
     * Bounds for the colour palettes the user saves from the video studio's
     * cinema panel: enough for a working library, small enough to travel in
     * every account payload.
     */
    public const MAX_COLOR_PALETTES = 24;
    public const MAX_PALETTE_COLORS = 12;
    public const MAX_PALETTE_NAME_LENGTH = 40;

    /**
     * Whether the "Saved memories" feature is enabled for the user.
     */
    public readonly bool $memories;

    /**
     * Whether the "Chat history" feature is enabled for the user.
     */
    public readonly bool $history;

    /**
     * Tool keys the user has explicitly disabled (opt-out model).
     * Empty array = all plan-enabled tools active. Keys include web_search,
     * web_read, web_extract, google_search, youtube, web_scrap, generate_media,
     * memory, canvas, ask_questions, connectors.
     * embedding_search is not toggleable.
     *
     * @var array<string>
     */
    public readonly array $disabledTools;

    /**
     * Keyboard shortcut ids the user has explicitly switched off (opt-out
     * model, like $disabledTools). Empty array = every shortcut active.
     *
     * The ids are opaque here on purpose: the catalogue lives in the client
     * (resources/assets/js/base/shortcuts-catalog.js), which is the only place
     * that knows what a shortcut is or does. Storing absence-means-enabled
     * rather than a per-shortcut map is what lets a shortcut added in a later
     * release arrive switched on without backfilling every row, and leaves a
     * stale id inert rather than needing a cleanup.
     *
     * @var array<string>
     */
    public readonly array $disabledShortcuts;

    /**
     * User-defined instructions applied to every chat, on top of the
     * assistant's own instructions.
     */
    public readonly ?string $instructions;

    /**
     * The name the assistant should address the user by.
     */
    public readonly ?string $preferredName;

    /**
     * Whether the user consented to receiving news and offers. Unlike the
     * feature toggles above this defaults to false: consent is given, not
     * assumed.
     */
    public readonly bool $marketing;

    /**
     * Default source selection by workspace and preset.
     *
     * @var array<string,array<string,string>>
     */
    public readonly array $templateSourceDefaults;

    /**
     * Colour palettes the user built (from an image or the colour wheel),
     * offered next to the built-in ones and written into the prompt.
     *
     * @var list<array{id:string,name:string,colors:list<string>}>
     */
    public readonly array $colorPalettes;

    /**
     * Keys that were actually present in the input, as opposed to filled in
     * from a default. Only these are carried over by mergeWith(), so that a
     * partial update — the chat capabilities modal posts nothing but
     * `disabled_tools` — leaves every untouched preference alone instead of
     * resetting it to its default.
     *
     * @var array<string>
     */
    private readonly array $defined;

    /**
     * Preferences constructor.
     *
     * @param array{
     *     memories?: bool,
     *     history?: bool,
     *     disabled_tools?: array<string>,
     *     disabled_shortcuts?: array<string>,
     *     instructions?: ?string,
     *     preferred_name?: ?string,
     *     marketing?: bool,
     *     template_source_defaults?: array<string,array<string,string>>,
     *     color_palettes?: list<array{id:string,name:string,colors:list<string>}>
     * }|null $data Optional associative array of user preferences.
     */
    public function __construct(?array $data = null)
    {
        $data = $data ?? [];

        $this->memories = (bool) ($data['memories'] ?? true);
        $this->history = (bool) ($data['history'] ?? true);
        $this->disabledTools = array_values(array_unique(array_map(
            // generate_image was renamed generate_media upstream (5.0); stored
            // preferences still carry the old key.
            fn(string $v): string => $v === 'generate_image' ? 'generate_media' : $v,
            array_filter(
                (array) ($data['disabled_tools'] ?? []),
                fn(mixed $v): bool => is_string($v)
            )
        )));

        $this->disabledShortcuts = array_values(array_filter(
            (array) ($data['disabled_shortcuts'] ?? []),
            fn(mixed $v): bool => is_string($v)
        ));

        $this->instructions = self::normalizeText(
            $data['instructions'] ?? null,
            self::MAX_INSTRUCTIONS_LENGTH
        );

        $this->preferredName = self::normalizeText(
            $data['preferred_name'] ?? null,
            self::MAX_PREFERRED_NAME_LENGTH
        );

        $this->marketing = (bool) ($data['marketing'] ?? false);

        $this->templateSourceDefaults = $this->normalizeTemplateSourceDefaults(
            $data['template_source_defaults'] ?? []
        );

        $this->colorPalettes = self::normalizeColorPalettes(
            $data['color_palettes'] ?? []
        );

        $this->defined = array_values(array_intersect(
            array_keys(self::defaults()),
            array_keys($data)
        ));
    }

    /**
     * Specify data which should be serialized to JSON.
     *
     * @return array{
     *     memories: bool,
     *     history: bool,
     *     disabled_tools: array<string>,
     *     disabled_shortcuts: array<string>,
     *     instructions: ?string,
     *     preferred_name: ?string,
     *     marketing: bool,
     *     template_source_defaults: array<string,array<string,string>>,
     *     color_palettes: list<array{id:string,name:string,colors:list<string>}>
     * }
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'memories' => $this->memories,
            'history' => $this->history,
            'disabled_tools' => $this->disabledTools,
            'disabled_shortcuts' => $this->disabledShortcuts,
            'instructions' => $this->instructions,
            'preferred_name' => $this->preferredName,
            'marketing' => $this->marketing,
            'template_source_defaults' => $this->templateSourceDefaults,
            'color_palettes' => $this->colorPalettes,
        ];
    }

    /**
     * Applies $preferences on top of this set, taking only the keys it
     * actually carried. Keys it never mentioned keep their current value.
     */
    public function mergeWith(Preferences $preferences): static
    {
        $incoming = $preferences->jsonSerialize();

        $patch = array_intersect_key(
            $incoming,
            array_flip($preferences->defined)
        );

        return new static(array_merge($this->jsonSerialize(), $patch));
    }

    public function getTemplateSourceDefault(
        string $workspaceId,
        string $presetId
    ): ?string {
        $workspaceId = trim($workspaceId);
        $presetId = trim($presetId);

        if ($workspaceId === '' || $presetId === '') {
            return null;
        }

        $value = $this->templateSourceDefaults[$workspaceId][$presetId] ?? null;
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    public function withTemplateSourceDefault(
        string $workspaceId,
        string $presetId,
        ?string $sourceId,
    ): static {
        $preferences = $this->jsonSerialize();
        $defaults = $preferences['template_source_defaults'] ?? [];

        $workspaceId = trim($workspaceId);
        $presetId = trim($presetId);
        $sourceId = $sourceId !== null ? trim($sourceId) : null;

        if ($workspaceId === '' || $presetId === '') {
            return new static($preferences);
        }

        if ($sourceId) {
            $defaults[$workspaceId] ??= [];
            $defaults[$workspaceId][$presetId] = $sourceId;
        } else {
            unset($defaults[$workspaceId][$presetId]);

            if (($defaults[$workspaceId] ?? []) === []) {
                unset($defaults[$workspaceId]);
            }
        }

        $preferences['template_source_defaults'] = $defaults;

        return new static($preferences);
    }

    /**
     * The full key set with its default values. Also serves as the allow-list
     * of recognised keys.
     *
     * @return array<string, mixed>
     */
    private static function defaults(): array
    {
        return [
            'memories' => true,
            'history' => true,
            'disabled_tools' => [],
            'disabled_shortcuts' => [],
            'instructions' => null,
            'preferred_name' => null,
            'marketing' => false,
            'template_source_defaults' => [],
            'color_palettes' => [],
        ];
    }

    /**
     * Trims free-text input and collapses an empty result to null, so that
     * "cleared" and "never set" are the same state downstream.
     */
    private static function normalizeText(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $maxLength);
    }

    /**
     * @param mixed $value
     * @return array<string,array<string,string>>
     */
    private function normalizeTemplateSourceDefaults(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $defaults = [];
        foreach ($value as $workspaceId => $presets) {
            if (!is_string($workspaceId) || trim($workspaceId) === '' || !is_array($presets)) {
                continue;
            }

            $workspaceId = trim($workspaceId);
            foreach ($presets as $presetId => $sourceId) {
                if (!is_string($presetId) || trim($presetId) === '' || !is_string($sourceId) || trim($sourceId) === '') {
                    continue;
                }

                $defaults[$workspaceId][trim($presetId)] = trim($sourceId);
            }
        }

        return $defaults;
    }

    /**
     * Keeps only well-formed palettes: a slug id, a trimmed name, and 1 to
     * MAX_PALETTE_COLORS colours as upper-case #RRGGBB. Anything else a
     * client sends is dropped rather than stored.
     *
     * @return list<array{id:string,name:string,colors:list<string>}>
     */
    private static function normalizeColorPalettes(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $palettes = [];
        $seen = [];

        foreach ($value as $palette) {
            // The API decodes JSON bodies into objects: each palette arrives
            // as a stdClass, not an array.
            if (is_object($palette)) {
                $palette = (array) $palette;
            }

            if (!is_array($palette) || count($palettes) >= self::MAX_COLOR_PALETTES) {
                continue;
            }

            $id = is_string($palette['id'] ?? null) ? trim($palette['id']) : '';
            if (!preg_match('/^[a-z0-9-]{1,40}$/', $id) || isset($seen[$id])) {
                continue;
            }

            $colors = [];
            foreach ((array) ($palette['colors'] ?? []) as $color) {
                if (is_string($color) && preg_match('/^#[0-9a-f]{6}$/i', trim($color))) {
                    $colors[] = strtoupper(trim($color));
                }
            }

            $colors = array_slice($colors, 0, self::MAX_PALETTE_COLORS);
            if ($colors === []) {
                continue;
            }

            $seen[$id] = true;
            $palettes[] = [
                'id' => $id,
                'name' => self::normalizeText($palette['name'] ?? null, self::MAX_PALETTE_NAME_LENGTH) ?? 'Palette',
                'colors' => $colors,
            ];
        }

        return $palettes;
    }
}
