<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use Shared\Infrastructure\I18n\Twig\GetTextExtension;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * The language map and the tone list feed three screens at once: the Writer
 * form, the admin writer settings, and the PromptKit default values. They used
 * to be pasted into each one.
 */
final class WriterFieldMacrosTest extends TestCase
{
    public function testLanguageOptionsSubmitTheNameThePromptWillUse(): void
    {
        $html = $this->render('f.language_options("label", "fr-FR", "No default")');

        self::assertStringContainsString('<option value="">No default</option>', $html);

        // The Writer and PromptKit submit the label, because that is the value
        // substituted into the prompt.
        self::assertStringContainsString('value="French (Français)" selected', $html);
        self::assertStringContainsString('value="German (Deutsch)"', $html);
    }

    public function testLanguageOptionsCanSubmitTheLocaleCodeForSettings(): void
    {
        $html = $this->render('f.language_options("code", "en-US")');

        // The admin screen stores a locale, not a display name.
        self::assertStringContainsString('<option value="en-US" selected>', $html);
        self::assertStringNotContainsString('<option value="">', $html);
    }

    public function testBothToneControlsOfferTheSameTones(): void
    {
        $options = $this->render('f.tone_options(null, "No default")');
        $radios = $this->render('f.tone_radios("tone")');

        self::assertSame(
            $this->tones($options, '/<option value="([^"]+)"/'),
            $this->tones($radios, '/<input type="radio" name="tone" value="([^"]+)"/'),
        );
        self::assertContains('Professional', $this->tones($radios, '/value="([^"]+)"/'));
    }

    private function render(string $call): string
    {
        $twig = new Environment(
            new FilesystemLoader(dirname(__DIR__, 3) . '/resources/views')
        );
        $twig->addExtension(new GetTextExtension());

        return $twig
            ->createTemplate(
                '{% import "snippets/fields/writer-fields.twig" as f %}{{ ' . $call . ' }}'
            )
            ->render([]);
    }

    /** @return array<int,string> */
    private function tones(string $html, string $pattern): array
    {
        preg_match_all($pattern, $html, $matches);

        return array_values(array_filter($matches[1], static fn(string $v): bool => $v !== ''));
    }
}
