<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n;

use Gettext\TranslatorInterface;

/**
 * The product's name in the interface is the one set in Settings › General ›
 * Name (r05). Around a hundred texts and their translations were written with
 * « Avatawork »; the name is swapped here, once, for every `__()` of the
 * server and the e-mails. Lower-case technical names (domains, paths) are left
 * alone: only the capitalised word is the product's name.
 */
final class BrandedTranslator implements TranslatorInterface
{
    public const SOURCE_NAME = 'Avatawork';

    public function __construct(private TranslatorInterface $inner, private string $name)
    {
    }

    /** Wraps $inner unless the configured name is empty or the source name itself. */
    public static function wrap(TranslatorInterface $inner, mixed $name): TranslatorInterface
    {
        $name = is_string($name) ? trim($name) : '';

        return $name === '' || $name === self::SOURCE_NAME ? $inner : new self($inner, $name);
    }

    private function brand(string $text): string
    {
        return str_replace(self::SOURCE_NAME, $this->name, $text);
    }

    public function noop(string $original): string
    {
        return $this->inner->noop($original);
    }
    public function gettext(string $original): string
    {
        return $this->brand($this->inner->gettext($original));
    }
    public function ngettext(string $original, string $plural, int $value): string
    {
        return $this->brand($this->inner->ngettext($original, $plural, $value));
    }
    public function dngettext(string $domain, string $original, string $plural, int $value): string
    {
        return $this->brand($this->inner->dngettext($domain, $original, $plural, $value));
    }
    public function npgettext(string $context, string $original, string $plural, int $value): string
    {
        return $this->brand($this->inner->npgettext($context, $original, $plural, $value));
    }
    public function pgettext(string $context, string $original): string
    {
        return $this->brand($this->inner->pgettext($context, $original));
    }
    public function dgettext(string $domain, string $original): string
    {
        return $this->brand($this->inner->dgettext($domain, $original));
    }
    public function dpgettext(string $domain, string $context, string $original): string
    {
        return $this->brand($this->inner->dpgettext($domain, $context, $original));
    }

    public function dnpgettext(string $domain, string $context, string $original, string $plural, int $value)
    {
        return $this->brand((string) $this->inner->dnpgettext($domain, $context, $original, $plural, $value));
    }
}
