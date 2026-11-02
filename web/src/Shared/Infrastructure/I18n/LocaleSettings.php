<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n;

use Easy\Container\Attributes\Inject;

/**
 * Which languages this installation offers, and which one it defaults to.
 *
 * Two sources, layered. `locale/locale.json` is the catalogue the release
 * ships — the codes that exist, their label and text direction — and it is read
 * during bootstrap, before there is a container or a database. The operator's
 * own choice of what to switch on lives in the `locale` option, and is laid
 * over the top.
 *
 * That layering is deliberate rather than tidy. `OptionResolver` returns an
 * empty map when the database cannot be reached, which is the normal state
 * during installation; a language list read only from options would be empty
 * exactly then, and an empty list makes `LocaleMiddleware` redirect away from
 * every locale-prefixed URL and the catalog builder produce nothing. Falling
 * back to the file keeps those paths working.
 */
class LocaleSettings
{
    /**
     * The language the source strings are written in.
     *
     * Its catalog is deliberately empty — a msgid already is the English text —
     * so it is never translated and has no completeness to report. This is a
     * property of the code, not a setting: an operator making German their
     * default does not make German the source language.
     */
    public const SOURCE = 'en-US';

    /** @var array<int,array<string,mixed>>|null */
    private ?array $resolved = null;

    /**
     * @param array<int,array<string,mixed>> $catalogue From locale.json
     * @param string $fallbackDefault From locale.json
     * @param array<string,mixed> $option The operator's choice, when stored
     */
    public function __construct(
        #[Inject('config.locale.locales')]
        private array $catalogue = [],
        #[Inject('config.locale.default')]
        private string $fallbackDefault = 'en-US',
        #[Inject('option.locale')]
        private array $option = [],
    ) {
    }

    /**
     * Every language the installation ships, each carrying whether it is on.
     *
     * @return array<int,array<string,mixed>>
     */
    public function all(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        $enabled = $this->chosen();
        $locales = [];

        foreach ($this->catalogue as $locale) {
            if (!isset($locale['code'])) {
                continue;
            }

            $locales[] = [
                ...$locale,
                'enabled' => $enabled === null
                    ? (bool) ($locale['enabled'] ?? false)
                    : in_array($locale['code'], $enabled, true),
                // Older themes read locale.name; keep it.
                'name' => $locale['code'],
            ];
        }

        return $this->resolved = $locales;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function enabled(): array
    {
        return array_values(array_filter(
            $this->all(),
            fn(array $locale) => $locale['enabled']
        ));
    }

    /**
     * @return string[]
     */
    public function enabledCodes(): array
    {
        return array_column($this->enabled(), 'code');
    }

    /**
     * @return string[] Every code the installation ships, enabled or not
     */
    public function codes(): array
    {
        return array_column($this->all(), 'code');
    }

    public function has(string $code): bool
    {
        return in_array($code, $this->codes(), true);
    }

    /**
     * The language a visitor gets when nothing else decides for them.
     */
    public function default(): string
    {
        $default = $this->option['default'] ?? null;

        if (is_string($default) && $default !== '' && $this->has($default)) {
            return $default;
        }

        return $this->fallbackDefault;
    }

    /**
     * The operator's chosen codes, or null when they have never chosen.
     *
     * An empty list counts as never having chosen: the save path refuses to
     * store one, so an empty value means the option is missing or the database
     * was unreachable, and the catalogue's own flags should decide.
     *
     * @return string[]|null
     */
    private function chosen(): ?array
    {
        $enabled = $this->option['enabled'] ?? null;

        if (!is_array($enabled) || !$enabled) {
            return null;
        }

        return array_values(array_filter($enabled, 'is_string'));
    }
}
