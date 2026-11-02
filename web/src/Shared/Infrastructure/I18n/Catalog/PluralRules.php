<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Catalog;

use Gettext\Languages\Language;
use Gettext\Translations;
use Throwable;

/**
 * Plural information for a locale.
 *
 * A catalog's own `Plural-Forms` header wins over CLDR: the existing msgstr[]
 * arrays were written against it, and silently switching the formula would
 * leave every plural entry with the wrong number of forms.
 */
class PluralRules
{
    /**
     * @param string[] $categories CLDR names (one, few, other, ...) when known
     * @param string[] $examples Sample numbers per category, same order
     */
    private function __construct(
        public readonly int $count,
        public readonly string $formula,
        public readonly array $categories = [],
        public readonly array $examples = [],
    ) {
    }

    public static function forCatalog(
        Translations $translations,
        string $language
    ): self {
        $header = $translations->getHeaders()->get('Plural-Forms');
        $fromHeader = $header ? self::parseHeader($header) : null;
        $fromCldr = self::fromCldr($language);

        if (!$fromHeader) {
            return $fromCldr ?? self::fallback();
        }

        // Only borrow the CLDR category names when the two agree on how many
        // forms there are; otherwise they would mislabel the msgstr slots.
        if ($fromCldr && $fromCldr->count === $fromHeader->count) {
            return new self(
                $fromHeader->count,
                $fromHeader->formula,
                $fromCldr->categories,
                $fromCldr->examples
            );
        }

        return $fromHeader;
    }

    public static function fromCldr(string $language): ?self
    {
        try {
            $info = Language::getById($language);
        } catch (Throwable) {
            return null;
        }

        if (!$info) {
            return null;
        }

        return new self(
            count($info->categories),
            $info->buildFormula(),
            array_map(fn($c) => $c->id, $info->categories),
            array_map(fn($c) => $c->examples ?? '', $info->categories),
        );
    }

    public static function fallback(): self
    {
        return new self(2, '(n != 1)', ['one', 'other'], ['1', '0, 2, 3, ...']);
    }

    public function header(): string
    {
        return sprintf('nplurals=%d; plural=%s;', $this->count, $this->formula);
    }

    /**
     * A human description of each msgstr slot, for the translation prompt.
     *
     * @return string[]
     */
    public function describeForms(): array
    {
        $forms = [];

        for ($i = 0; $i < $this->count; $i++) {
            $label = $this->categories[$i] ?? null;
            $examples = $this->examples[$i] ?? null;

            $forms[] = match (true) {
                $label && $examples => sprintf('%s (used for %s)', $label, $examples),
                (bool) $label => $label,
                default => sprintf('form %d', $i),
            };
        }

        return $forms;
    }

    private static function parseHeader(string $header): ?self
    {
        if (!preg_match('/nplurals\s*=\s*(\d+)/i', $header, $m)) {
            return null;
        }

        $count = (int) $m[1];

        if ($count < 1) {
            return null;
        }

        $formula = preg_match('/plural\s*=\s*(.+?);?\s*$/is', $header, $f)
            ? trim($f[1])
            : '0';

        return new self($count, $formula);
    }
}
