<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use Gettext\Translation;
use Gettext\Translations;
use Gettext\Translator;
use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\I18n\BrandedTranslator;

final class BrandedTranslatorTest extends TestCase
{
    public function testTheInterfaceShowsTheNameSetInTheSettings(): void
    {
        $translations = Translations::create();
        $entry = Translation::create(null, 'Avatawork will turn the raw transcript into a summary.');
        $entry->translate('Avatawork va transformer la transcription brute en résumé.');
        $translations->add($entry);
        $inner = Translator::createFromTranslations($translations);

        $branded = BrandedTranslator::wrap($inner, 'Portia');
        // The translation and an untranslated source text both get the name (r05)…
        self::assertSame('Portia va transformer la transcription brute en résumé.', $branded->gettext('Avatawork will turn the raw transcript into a summary.'));
        self::assertSame('Open Portia', $branded->gettext('Open Avatawork'));
        self::assertSame('Portia — the routine stopped', $branded->pgettext('subject', 'Avatawork — the routine stopped'));
        // …but not a technical lower-case name.
        self::assertSame('See docs.avatawork.com', $branded->gettext('See docs.avatawork.com'));

        // No name set, or the source name itself: nothing to swap.
        self::assertSame($inner, BrandedTranslator::wrap($inner, ''));
        self::assertSame($inner, BrandedTranslator::wrap($inner, 'Avatawork'));
    }
}
