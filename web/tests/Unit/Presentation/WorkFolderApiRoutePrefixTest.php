<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A nested API class inherits its parent's `#[Path]` prefix. Repeating that
 * prefix on the child compiles, passes every other test, and produces routes
 * like /api/work-folders/work-folders/... that nothing can ever reach — the
 * web import module shipped that way and was silently unusable.
 */
final class WorkFolderApiRoutePrefixTest extends TestCase
{
    private const PARENT_PREFIX = '/work-folders';
    private const PARENT_CLASS = \Presentation\RequestHandlers\Api\WorkFolders\WorkFoldersApi::class;

    public function testNoWorkFolderApiRepeatsItsParentPrefix(): void
    {
        $offenders = [];
        foreach ($this->workFolderApiClasses() as $file => $class) {
            // Only classes that inherit the prefix can double it. The modules
            // extending Api directly carry the whole path themselves and are
            // perfectly correct.
            if (!is_subclass_of($class, self::PARENT_CLASS)) {
                continue;
            }

            $path = $this->declaredPath($class);
            if ($path !== null && str_starts_with($path, self::PARENT_PREFIX)) {
                $offenders[] = sprintf('%s declares %s', basename($file), $path);
            }
        }

        self::assertSame([], $offenders, implode("\n", [
            'These API classes repeat the /work-folders prefix their parent already provides,',
            'which doubles it in the compiled route and makes every endpoint unreachable.',
            ...$offenders,
        ]));
    }

    /** @return array<string,class-string> */
    private function workFolderApiClasses(): array
    {
        $root = dirname(__DIR__, 3) . '/src/Presentation/RequestHandlers/Api/WorkFolders';
        $classes = [];

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            if (
                !preg_match('/namespace\s+([^;]+);/', $source, $namespace)
                || !preg_match('/(?:final\s+)?(?:abstract\s+)?class\s+(\w+)/', $source, $name)
            ) {
                continue;
            }

            $class = trim($namespace[1]) . '\\' . $name[1];
            if (class_exists($class)) {
                $classes[$file->getPathname()] = $class;
            }
        }

        return $classes;
    }

    /** The `#[Path]` declared on the class itself, ignoring inherited ones. */
    private function declaredPath(string $class): ?string
    {
        $reflection = new ReflectionClass($class);
        foreach ($reflection->getAttributes() as $attribute) {
            if (!str_ends_with($attribute->getName(), '\\Path')) {
                continue;
            }
            $arguments = $attribute->getArguments();
            $path = $arguments[0] ?? $arguments['path'] ?? null;

            return is_string($path) ? $path : null;
        }

        return null;
    }
}
