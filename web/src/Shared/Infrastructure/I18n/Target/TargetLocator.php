<?php

declare(strict_types=1);

namespace Shared\Infrastructure\I18n\Target;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;

/**
 * Finds the things that own locale catalogs.
 *
 * Packages are discovered from disk rather than from the plugin repository:
 * the maintainer extracting strings wants the sources under `extra/artifacts`,
 * which is where the catalogs have to be written so the shipped package
 * carries them.
 */
class TargetLocator
{
    /**
     * Stands for every target at once, both as `--target=all` and as the first
     * entry in the picker. No package can collide with it: package keys are
     * `vendor/name`.
     */
    public const ALL = 'all';

    /** Sub-directory holding the shippable package in a theme source repo. */
    private const NESTED_PACKAGE_DIRS = ['static', 'release'];

    private const SCAN_EXTENSIONS = ['twig', 'php', 'js'];

    public function __construct(
        #[Inject('config.dirs.root')]
        private string $rootDir,
        #[Inject('config.dirs.locale')]
        private string $localeDir,
        #[Inject('config.dirs.views')]
        private string $viewsDir,
        #[Inject('config.dirs.extensions')]
        private string $extDir,
        #[Inject('config.dirs.artifacts')]
        private string $artifactsDir,
    ) {}

    /**
     * @return string[] The file extensions every scan looks at
     */
    public static function scanExtensions(): array
    {
        return self::SCAN_EXTENSIONS;
    }

    public function core(): Target
    {
        return new Target(
            key: Target::KIND_CORE,
            label: 'Core application',
            kind: Target::KIND_CORE,
            baseDir: $this->rootDir,
            localeDir: $this->localeDir,
            domain: 'messages',
            filename: 'messages',
            scanDirs: array_values(array_filter([
                $this->viewsDir,
                $this->rootDir . '/resources/emails',
                $this->rootDir . '/resources/assets/js',
                $this->rootDir . '/src',
            ], 'is_dir')),
        );
    }

    /**
     * Every plugin and theme found on disk, keyed by `vendor/name`.
     *
     * @return Target[]
     */
    public function packages(): array
    {
        $targets = [];

        foreach ([$this->artifactsDir, $this->extDir] as $parent) {
            foreach (glob($parent . '/*/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $target = $this->packageAt($dir);

                if ($target && !isset($targets[$target->key])) {
                    $targets[$target->key] = $target;
                }
            }
        }

        ksort($targets);

        return $targets;
    }

    /**
     * Core plus every discovered package.
     *
     * @return Target[]
     */
    public function all(): array
    {
        return [Target::KIND_CORE => $this->core()] + $this->packages();
    }

    /**
     * Resolve `--target` values against core and the discovered packages.
     *
     * @param string[] $keys
     * @return Target[]
     * @throws InvalidArgumentException When a key matches nothing
     */
    public function resolve(array $keys): array
    {
        $available = $this->all();

        if (in_array(self::ALL, $keys, true)) {
            return $available;
        }

        $targets = [];

        foreach ($keys as $key) {
            if (!isset($available[$key])) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown target "%s". Available: %s, %s',
                    $key,
                    self::ALL,
                    implode(', ', array_keys($available))
                ));
            }

            $targets[$key] = $available[$key];
        }

        return $targets;
    }

    /**
     * A target for an arbitrary directory, as passed to `--path`.
     *
     * This is how a theme gets translated from its own repository, so the
     * catalogs land in the sources rather than in the installed copy under
     * `extra/`, which the next theme update replaces. The repository root may
     * be given: the package inside it is found the same way as on discovery.
     */
    public function custom(
        string $path,
        ?string $localeDir = null,
        ?string $domain = null
    ): Target {
        $dir = $this->realpath($path);

        if (!$dir) {
            throw new InvalidArgumentException(
                sprintf('Path "%s" does not exist.', $path)
            );
        }

        [$baseDir, $manifest] = $this->locatePackage($dir);
        $domain ??= $manifest && $this->isTheme($manifest) ? 'theme' : 'messages';

        return new Target(
            key: $dir,
            label: $manifest['name'] ?? basename($dir),
            kind: Target::KIND_CUSTOM,
            baseDir: $baseDir,
            localeDir: $localeDir
                ? ($this->realpath($localeDir) ?: $localeDir)
                : $baseDir . '/locale',
            domain: $domain,
            filename: $domain === 'theme' ? 'theme' : 'messages',
            scanDirs: [$baseDir],
        );
    }

    private function packageAt(string $dir): ?Target
    {
        [$baseDir, $manifest] = $this->locatePackage($dir);

        if (!$manifest || !isset($manifest['name'])) {
            return null;
        }

        $type = $manifest['type'] ?? '';

        if (!in_array($type, ['avatawork-plugin', 'avatawork-theme'], true)) {
            return null;
        }

        $isTheme = $this->isTheme($manifest);

        return new Target(
            key: $manifest['name'],
            label: $manifest['extra']['title'] ?? $manifest['name'],
            kind: $isTheme ? Target::KIND_THEME : Target::KIND_PLUGIN,
            baseDir: $baseDir,
            localeDir: $baseDir . '/locale',
            // Plugin templates call plain __() and p__(), i.e. the default
            // domain, so their catalogs have to merge onto the core one.
            // Themes are addressed explicitly with dp__('theme', ...).
            domain: $isTheme ? 'theme' : 'messages',
            filename: $isTheme ? 'theme' : 'messages',
            scanDirs: [$baseDir],
        );
    }

    /**
     * The directory holding the package manifest, and the manifest itself.
     *
     * A theme source repo keeps the shippable package one level down; the repo
     * root holds the build tooling instead. When no manifest is found anywhere,
     * the directory itself is the package.
     *
     * @return array{0:string,1:array<string,mixed>|null}
     */
    private function locatePackage(string $dir): array
    {
        if ($manifest = $this->manifest($dir)) {
            return [$dir, $manifest];
        }

        foreach (self::NESTED_PACKAGE_DIRS as $nested) {
            if ($manifest = $this->manifest($dir . '/' . $nested)) {
                return [$dir . '/' . $nested, $manifest];
            }
        }

        return [$dir, null];
    }

    /** @return array<string,mixed>|null */
    private function manifest(string $dir): ?array
    {
        $file = $dir . '/composer.json';

        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string,mixed> $manifest */
    private function isTheme(array $manifest): bool
    {
        return ($manifest['type'] ?? '') === 'avatawork-theme';
    }

    private function realpath(string $path): ?string
    {
        $resolved = realpath($path);

        return $resolved === false ? null : rtrim($resolved, '/');
    }
}
