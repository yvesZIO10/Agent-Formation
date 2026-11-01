<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use FilesystemIterator;
use Gettext\Loader\StrictPoLoader;
use Gettext\Scanner\PhpScanner;
use Gettext\Translations;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Shared\Infrastructure\I18n\Twig\GetTextExtension;
use Shared\Infrastructure\I18n\Twig\Scanner;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

final class FrenchLocaleCoverageTest extends TestCase
{
    private const PLACEHOLDER_PATTERN = '/%(?:\d+\$)?[-+0-9.]*[bcdeEfFgGosuxX]|:[A-Za-z_][A-Za-z0-9_]*|\{[A-Za-z_][A-Za-z0-9_]*\}/u';

    private static ?Translations $catalog = null;

    public function testCatalogIsStrictlyValidAndPreservesPlaceholders(): void
    {
        $loader = new StrictPoLoader();
        $catalog = $loader->loadFile($this->root() . '/locale/fr-FR/LC_MESSAGES/messages.po');

        self::assertSame([], $loader->getWarnings());
        self::assertGreaterThan(4_000, count($catalog));

        foreach ($catalog as $translation) {
            $translated = (string) ($translation->getTranslation() ?? '');
            self::assertStringNotContainsString("\u{FFFD}", $translated);

            if ($translated !== '') {
                self::assertSame(
                    $this->placeholders($translation->getOriginal()),
                    $this->placeholders($translated),
                    $translation->getOriginal()
                );
            }

            // getPluralTranslations() starts at msgstr[1] (msgstr[0] is
            // getTranslation(), checked above), so every entry is a plural form.
            foreach ($translation->getPluralTranslations() as $pluralTranslation) {
                if ($pluralTranslation === '') {
                    continue;
                }

                self::assertSame(
                    $this->placeholders((string) $translation->getPlural()),
                    $this->placeholders($pluralTranslation),
                    $translation->getOriginal()
                );
            }
        }
    }

    /** @dataProvider criticalTranslationProvider */
    public function testCriticalUserFacingMessagesAreTranslated(
        ?string $context,
        string $original,
        string $expected
    ): void {
        $translation = $this->catalog()->find($context, $original);

        self::assertNotNull($translation, $original . ' is missing from the French catalog.');
        self::assertSame($expected, $translation->getTranslation());
    }

    public function testCatalogContainsEveryTwigAndPhpMessage(): void
    {
        $root = $this->root();
        $extracted = Translations::create('messages');
        $twig = new Environment(new ArrayLoader());
        $twig->addExtension(new GetTextExtension());
        $twig->registerUndefinedFilterCallback(
            static fn (string $name) => new TwigFilter($name, static fn ($value) => $value)
        );
        $twig->registerUndefinedFunctionCallback(
            static fn (string $name) => new TwigFunction($name, static fn () => null)
        );
        $twig->registerUndefinedTestCallback(
            static fn (string $name) => new TwigTest($name, static fn () => false)
        );

        $twigScanner = new Scanner($twig, $root, $extracted);
        $twigScanner->setDefaultDomain('messages');

        $phpScanner = new PhpScanner($extracted);
        $phpScanner->setDefaultDomain('messages');
        $phpScanner->ignoreInvalidFunctions(true);

        $this->scan(
            $root . '/resources/views',
            ['twig'],
            static fn (string $file) => $twigScanner->scanFile($file)
        );
        foreach ([$root . '/src', $root . '/helpers', $root . '/bootstrap'] as $directory) {
            $this->scan(
                $directory,
                ['php'],
                static fn (string $file) => $phpScanner->scanFile($file)
            );
        }

        $missing = [];
        foreach ($extracted as $translation) {
            if (
                $this->catalog()->find(
                    $translation->getContext(),
                    $translation->getOriginal()
                ) === null
            ) {
                $missing[] = $translation->getOriginal();
            }
        }

        sort($missing);
        self::assertSame([], $missing, 'Run the locale extraction before updating translations.');
    }

    public function testTranslatedJavascriptMessagesAreExposedToTheClient(): void
    {
        $root = $this->root();
        $catalogFile = $root . '/resources/assets/locales/generated/fr-FR.json';
        self::assertFileExists($catalogFile, 'Run npm run assets:locales before the tests.');
        $clientKeys = array_fill_keys(
            array_keys(json_decode(
                (string) file_get_contents($catalogFile),
                true,
                flags: JSON_THROW_ON_ERROR,
            )),
            true,
        );

        $missing = [];
        $this->scan(
            $root . '/resources/assets/js',
            ['js', 'jsx'],
            function (string $file) use (&$missing, $clientKeys): void {
                $source = (string) file_get_contents($file);
                $patterns = [
                    "/(?<![A-Za-z0-9_$])__\\(\\s*'((?:\\\\.|[^'\\\\])*)'/s",
                    '/(?<![A-Za-z0-9_$])__\\(\\s*"((?:\\\\.|[^"\\\\])*)"/s',
                ];

                foreach ($patterns as $pattern) {
                    preg_match_all($pattern, $source, $matches);
                    foreach ($matches[1] ?? [] as $encodedKey) {
                        $key = stripcslashes($encodedKey);
                        $translation = $this->catalog()->find(null, $key)?->getTranslation();
                        if (
                            $translation !== null
                            && $translation !== ''
                            && $translation !== $key
                            && !isset($clientKeys[$key])
                        ) {
                            $missing[$key][] = $this->relativePath($file);
                        }
                    }
                }
            }
        );

        ksort($missing);
        self::assertSame([], $missing, 'Translated JavaScript messages must exist in the generated catalog.');
    }

    public static function criticalTranslationProvider(): iterable
    {
        yield ['heading', 'Data portability', 'Portabilité des données'];
        yield ['label', 'Export my data', 'Exporter mes données'];
        yield ['button', 'Download export', 'Télécharger l’export'];
        yield [null, 'Usage credits', 'Crédits d’utilisation'];
        yield ['heading', 'Usage credits', 'Crédits d’utilisation'];
        yield ['label', 'Credit balance', 'Solde de crédits'];
        yield [null, 'Next billing on %s', 'Prochaine facturation le %s'];
        yield ['heading', 'Usage', 'Utilisation'];
        yield [null, ':count credits left', ':count crédits restants'];
        yield [null, 'PromptKit template has been created successfully!', 'Le modèle PromptKit a été créé avec succès !'];
        yield [null, 'Unable to open transcription in editor.', 'Impossible d’ouvrir la transcription dans l’éditeur.'];
        yield [null, 'Audio recording is not supported in this browser.', 'L’enregistrement audio n’est pas pris en charge par ce navigateur.'];
        yield [null, 'Lip sync', 'Synchronisation labiale'];
        yield [null, 'Your erasure request has been recorded.', 'Votre demande d’effacement a été enregistrée.'];
    }

    private function catalog(): Translations
    {
        if (self::$catalog === null) {
            self::$catalog = (new StrictPoLoader())->loadFile(
                $this->root() . '/locale/fr-FR/LC_MESSAGES/messages.po'
            );
        }

        return self::$catalog;
    }

    private function placeholders(string $value): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $value, $matches);
        $placeholders = $matches[0] ?? [];
        sort($placeholders);

        return $placeholders;
    }

    private function scan(string $directory, array $extensions, callable $callback): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if (!$file->isFile() || !in_array(strtolower($file->getExtension()), $extensions, true)) {
                continue;
            }

            $callback($file->getPathname());
        }
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private function relativePath(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen($this->root()) + 1));
    }
}
