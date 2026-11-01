<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n;

use Easy\Container\Attributes\Inject;
use Gettext\Loader\PoLoader;
use Gettext\Translator;
use Gettext\TranslatorFunctions;
use Gettext\TranslatorInterface;

/**
 * Interface texts for someone who is not the current request: an e-mail
 * written by a worker, a notice sent to another member.
 *
 * `LocaleMiddleware` installs the translator of the person browsing. Workers
 * and the cron have none, so `__()` does not even exist there, and a text
 * written in the source language (English) would reach French accounts in
 * English. This gives them the recipient's language, or the platform default.
 */
class LocaleTranslator
{
    /** @var array<string,Translator> */
    private static array $translators = [];

    public function __construct(
        #[Inject('config.dirs.locale')]
        private string $localeDir,
        private LocaleSettings $settings,
        #[Inject('option.site.name')]
        private mixed $siteName = null,
    ) {
    }

    /**
     * Runs $callback with the texts of $locale, then puts the previous
     * translator back. A null or disabled locale means the platform default;
     * null also keeps the translator of the current request when there is one.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function within(?string $locale, callable $callback): mixed
    {
        $previous = $this->current();
        if ($locale === null && $previous !== null) {
            return $callback();
        }

        TranslatorFunctions::register($this->translator($locale));
        try {
            return $callback();
        } finally {
            TranslatorFunctions::register($previous ?? $this->translator(null));
        }
    }

    private function translator(?string $locale): TranslatorInterface
    {
        $enabled = $this->settings->enabledCodes();
        $code = $locale !== null && in_array($locale, $enabled, true) ? $locale : $this->settings->default();
        if (!isset(self::$translators[$code])) {
            $file = $this->localeDir . '/' . $code . '/LC_MESSAGES/messages.po';
            self::$translators[$code] = is_file($file)
                ? Translator::createFromTranslations((new PoLoader())->loadFile($file))
                : new Translator();
        }

        // The product's name, as set in Settings › General (r05).
        return BrandedTranslator::wrap(self::$translators[$code], $this->siteName);
    }

    private function current(): ?TranslatorInterface
    {
        try {
            return TranslatorFunctions::getTranslator();
        } catch (\TypeError) {
            return null;
        }
    }
}
