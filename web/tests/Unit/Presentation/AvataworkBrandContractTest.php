<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class AvataworkBrandContractTest extends TestCase
{
    private const TEXT_EXTENSIONS = [
        'css',
        'html',
        'js',
        'json',
        'md',
        'php',
        'po',
        'twig',
        'xml',
        'yaml',
        'yml',
    ];

    public function testRuntimeSourcesDoNotContainTheLegacyProductName(): void
    {
        $legacyProductName = 'aik' . 'eedo';

        foreach ($this->runtimeTextFiles() as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                $legacyProductName,
                strtolower($contents),
                $this->relativePath($path) . ' still contains the legacy product name.'
            );
        }
    }

    /** @dataProvider layoutProvider */
    public function testLayoutsAlwaysExposeTheAvataworkBrand(string $relativePath): void
    {
        $layout = $this->read($relativePath);

        self::assertStringContainsString('set site_name =', $layout);
        self::assertStringContainsString("'Avatawork'", $layout);
        self::assertStringContainsString('meta name="description"', $layout);
        self::assertStringContainsString('site_name', $layout);
    }

    public function testPublicThemeDefinesAvataworkSocialMetadata(): void
    {
        $layout = $this->read('packages/avatawork/default/layouts/theme.twig');

        self::assertStringContainsString('property="og:site_name"', $layout);
        self::assertStringContainsString('property="og:title"', $layout);
        self::assertStringContainsString('property="og:description"', $layout);
        self::assertStringContainsString('name="twitter:card"', $layout);
        self::assertStringContainsString('href="/app.webmanifest"', $layout);
    }

    public function testPublicThemeIdentityCannotBeOverriddenByAdminOptions(): void
    {
        $layout = $this->read('packages/avatawork/default/layouts/theme.twig');
        $header = $this->read('packages/avatawork/default/sections/header.twig');
        $footer = $this->read('packages/avatawork/default/sections/footer.twig');
        $surface = $layout . $header . $footer;

        self::assertStringContainsString("set site_name = 'Avatawork'", $layout);
        self::assertStringContainsString(
            '/assets/favicon.f7d410b6.svg',
            $surface
        );
        self::assertStringNotContainsString('option.brand', $surface);
        self::assertStringNotContainsString('option.site.name', $surface);
        self::assertStringNotContainsString('option.site.description', $surface);
        self::assertStringNotContainsString('option.site.keywords', $surface);
        self::assertStringNotContainsString('THEME_ASSETS_SERVER', $surface);
        self::assertStringNotContainsString('®', $surface);
    }

    public function testPublicNarrativeIsSpecificToTheAvataworkWorkflow(): void
    {
        $surface = $this->activeThemeSurface();

        foreach (
            [
                'Avatawork',
                'Work folders',
                'PromptKit',
                'Coach',
                'Progression',
                'Text, image, audio and video',
                'Client presentation',
                'PRIVATE',
                'WORKSPACE',
                'PUBLIC',
            ] as $required
        ) {
            self::assertStringContainsString($required, $surface);
        }

        foreach (
            [
                'masterpiece',
                'limitless possibilities',
                'making money today',
                'support 24/7',
                'Cal("init"',
                'app.cal.com',
            ] as $prohibited
        ) {
            self::assertStringNotContainsString(
                strtolower($prohibited),
                strtolower($surface)
            );
        }
    }

    public function testAdminDashboardNarrativeIsSpecificToAvatawork(): void
    {
        $dashboard = $this->read(
            'resources/views/templates/admin/dashboard.twig'
        );
        $onboarding = $this->read(
            'resources/views/sections/admin/dashboard/get-started.twig'
        );
        $stats = $this->read(
            'resources/views/sections/admin/dashboard/stats.twig'
        );
        $surface = $dashboard . $onboarding . $stats;

        foreach (
            [
                'Welcome to Avatawork, %s',
                'Coordinate work, AI, and client approvals from one place.',
                'Configure Avatawork',
                'Avatawork at a glance',
            ] as $required
        ) {
            self::assertStringContainsString($required, $surface);
        }

        self::assertStringNotContainsString('awesome tools', $surface);
    }

    public function testThemeCatalogsDoNotRetainRetiredMarketingCopy(): void
    {
        $catalogs = glob(
            $this->root()
                . '/packages/avatawork/default/locale/*/LC_MESSAGES/theme.po'
        ) ?: [];
        self::assertNotEmpty($catalogs);

        foreach ($catalogs as $catalog) {
            $contents = file_get_contents($catalog);
            self::assertIsString($contents);
            self::assertStringNotContainsString(
                'Transforming ideas into AI generated masterpieces',
                $contents,
                $this->relativePath($catalog)
            );
            self::assertStringNotContainsString(
                'Unlock limitless possibilities',
                $contents,
                $this->relativePath($catalog)
            );
            self::assertStringNotContainsString(
                'start making money today',
                $contents,
                $this->relativePath($catalog)
            );
        }

        self::assertSame(
            [],
            glob(
                $this->root()
                    . '/resources/views/sections/dashboard/*landing.twig'
            ) ?: [],
            'Retired dashboard landing fragments must not remain in runtime views.'
        );
    }

    public function testPublicThemeLoadsNoRemoteFontOrThirdPartyEmbed(): void
    {
        $surface = $this->activeThemeSurface();

        self::assertStringNotContainsString('fonts.googleapis.com', $surface);
        self::assertStringNotContainsString('fonts.gstatic.com', $surface);
        self::assertStringNotContainsString('cdn.jsdelivr.net', $surface);
        self::assertStringNotContainsString('http://', $surface);
        self::assertStringNotContainsString('https://', $surface);
        self::assertStringNotContainsString('<script type="text/javascript">', $surface);
        self::assertStringContainsString('support@avatawork.com', $surface);
    }

    public function testPublishedThemeAssetsAreMinimalAndFingerprintVerified(): void
    {
        $package = json_decode(
            $this->read('packages/avatawork/default/composer.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $manifest = json_decode(
            $this->read('packages/avatawork/default/.vite/manifest.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );

        self::assertSame('2.1.0', $package['version']);
        self::assertSame('https://avatawork.com', $package['homepage']);
        self::assertSame(
            ['email' => 'support@avatawork.com'],
            $package['support']
        );
        self::assertSame(
            ['src/css/index.css', 'src/js/index.js'],
            array_keys($manifest)
        );

        $publishedFiles = [];
        foreach ($package['extra']['public'] as $entry) {
            if ($entry === '.vite') {
                continue;
            }

            self::assertIsArray($entry);
            self::assertSame($entry['source'], $entry['target']);
            self::assertMatchesRegularExpression(
                '#^assets/avatawork-public\.[a-f0-9]{8}\.(?:css|js)$#',
                $entry['source']
            );

            $path = $this->root()
                . '/packages/avatawork/default/'
                . $entry['source'];
            self::assertFileExists($path);
            preg_match('/\.([a-f0-9]{8})\.(?:css|js)$/', $path, $hash);
            self::assertSame(
                $hash[1],
                substr((string) hash_file('sha256', $path), 0, 8)
            );
            $publishedFiles[] = $entry['source'];
        }

        self::assertCount(2, $publishedFiles);
        self::assertSame(
            array_values(array_map(
                static fn(array $entry): string => $entry['file'],
                $manifest
            )),
            $publishedFiles
        );
        self::assertStringNotContainsString(
            '.webp',
            json_encode($package['extra']['public'], JSON_THROW_ON_ERROR)
        );
        self::assertStringNotContainsString(
            '.png',
            json_encode($manifest, JSON_THROW_ON_ERROR)
        );
    }

    public function testPublicLogoutUsesPostAndCsrfHeaderOnly(): void
    {
        $header = $this->read('packages/avatawork/default/sections/header.twig');
        $javascript = $this->read(
            'packages/avatawork/default/assets/avatawork-public.71ba96d4.js'
        );

        self::assertStringContainsString('method="post"', $header);
        self::assertStringContainsString('action="/logout"', $header);
        self::assertStringNotContainsString('href="/logout"', $header);
        self::assertStringContainsString('"X-CSRF-Token": token', $javascript);
        self::assertStringContainsString('credentials: "same-origin"', $javascript);
        self::assertStringContainsString('event.preventDefault()', $javascript);
    }

    public function testPublicThemeIncludesKeyboardResponsiveAndMotionContracts(): void
    {
        $layout = $this->read('packages/avatawork/default/layouts/theme.twig');
        $header = $this->read('packages/avatawork/default/sections/header.twig');
        $css = $this->read(
            'packages/avatawork/default/assets/avatawork-public.9f5409d8.css'
        );

        self::assertStringContainsString('class="aw-skip-link"', $layout);
        self::assertStringContainsString('id="main-content"', $layout);
        self::assertStringContainsString('tabindex="-1"', $layout);
        self::assertStringContainsString('aria-label=', $header);
        self::assertStringContainsString('aria-pressed="false"', $header);
        self::assertStringContainsString(':focus-visible', $css);
        self::assertStringContainsString(
            '@media (prefers-reduced-motion: reduce)',
            $css
        );
        self::assertStringContainsString('@media (max-width:', $css);
    }

    public function testFrenchIsPrimaryAndEnglishIsAnEnabledFallback(): void
    {
        $locales = json_decode(
            $this->read('locale/locale.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        $enabled = [];
        foreach ($locales['locales'] as $locale) {
            if ($locale['enabled']) {
                $enabled[] = $locale['code'];
            }
        }

        self::assertSame('fr-FR', $locales['default']);
        self::assertContains('fr-FR', $enabled);
        self::assertContains('en-US', $enabled);

        $frenchCatalog = $this->read(
            'packages/avatawork/default/locale/fr-FR/LC_MESSAGES/theme.po'
        );
        $englishCatalog = $this->read(
            'packages/avatawork/default/locale/en-US/LC_MESSAGES/theme.po'
        );
        self::assertStringContainsString('"Language: fr_FR\\n"', $frenchCatalog);
        self::assertStringContainsString('"Language: en_US\\n"', $englishCatalog);

        preg_match_all(
            "/d__\\('theme', '([^']+)'\\)/",
            $this->activeThemeSurface(),
            $matches
        );
        $messages = array_values(array_unique($matches[1]));
        self::assertNotEmpty($messages);

        foreach ($messages as $message) {
            $encoded = json_encode(
                $message,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
            self::assertMatchesRegularExpression(
                '/^msgid '
                    . preg_quote($encoded, '/')
                    . '\Rmsgstr ".+"$/m',
                $frenchCatalog,
                'Missing French public-theme translation for: ' . $message
            );
        }
    }

    public function testFrontendVersionMatchesTheApplicationVersion(): void
    {
        $package = json_decode($this->read('package.json'), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(trim($this->read('VERSION')), $package['version']);
    }

    public static function layoutProvider(): array
    {
        return [
            'application' => ['resources/views/layouts/base.twig'],
            'public theme' => ['packages/avatawork/default/layouts/theme.twig'],
        ];
    }

    /** @return list<string> */
    private function runtimeTextFiles(): array
    {
        $files = [];

        $directories = [
            'bin',
            'bootstrap',
            'config',
            'data',
            'extra',
            'helpers',
            'locale',
            'migrations',
            'packages',
            'resources',
            'scripts',
            'src',
        ];

        foreach ($directories as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $this->root() . '/' . $directory,
                    FilesystemIterator::SKIP_DOTS
                )
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                if (!in_array(strtolower($file->getExtension()), self::TEXT_EXTENSIONS, true)) {
                    continue;
                }

                $files[] = $file->getPathname();
            }
        }

        foreach (['composer.json', 'package.json', 'public/app.webmanifest'] as $relativePath) {
            $files[] = $this->root() . '/' . $relativePath;
        }

        return $files;
    }

    private function read(string $relativePath): string
    {
        $contents = file_get_contents($this->root() . '/' . $relativePath);
        self::assertIsString($contents);

        return $contents;
    }

    private function activeThemeSurface(): string
    {
        $surface = '';
        foreach (
            [
                'packages/avatawork/default/layouts/*.twig',
                'packages/avatawork/default/templates/*.twig',
                'packages/avatawork/default/sections/*.twig',
            ] as $pattern
        ) {
            foreach (glob($this->root() . '/' . $pattern) ?: [] as $path) {
                $contents = file_get_contents($path);
                self::assertIsString($contents);
                $surface .= "\n" . $contents;
            }
        }

        return $surface;
    }

    private function relativePath(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen($this->root()) + 1));
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
