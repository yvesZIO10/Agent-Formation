<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * US-052: every environment variable the application reads is documented in
 * .env.example, and every documented variable is marked REQUIRED or optional.
 */
final class EnvironmentVariableContractTest extends TestCase
{
    private const SOURCES = ['src', 'bootstrap', 'config', 'scripts', 'bin', 'helpers'];

    /** Server/runtime variables that are not configuration. */
    private const NOT_CONFIGURATION = ['DOCUMENT_ROOT', 'HOME', 'PATH'];

    private const READ_PATTERN = '/(?:\benv|\bgetenv|->environment)\(\s*[\'"]([A-Z][A-Z0-9_]+)[\'"]'
        . '|\$_ENV\[\s*[\'"]([A-Z][A-Z0-9_]+)[\'"]\s*\]'
        . '|EnvironmentBoolean::read\(\s*[\'"]([A-Z][A-Z0-9_]+)[\'"]/';

    public function testEveryVariableReadByTheCodeIsDocumented(): void
    {
        $documented = $this->documentedVariables();
        $missing = [];

        foreach ($this->variablesReadByTheCode() as $name => $files) {
            if (!isset($documented[$name]) && !in_array($name, self::NOT_CONFIGURATION, true)) {
                $missing[] = $name . ' (' . implode(', ', $files) . ')';
            }
        }

        self::assertSame([], $missing, 'Undocumented environment variables: ' . implode('; ', $missing));
    }

    public function testEveryDocumentedVariableStatesWhetherItIsRequired(): void
    {
        $lines = explode("\n", $this->envExample());
        $untagged = [];
        $tagged = false;

        foreach ($lines as $line) {
            if (str_starts_with($line, '# ####')) {
                continue;
            }
            if (preg_match('/^#\s*\[(REQUIRED|optional)/', $line) === 1) {
                $tagged = true;
                continue;
            }
            if (preg_match('/^#?\s*([A-Z][A-Z0-9_]+)=/', $line, $match) === 1) {
                if (!$tagged) {
                    $untagged[] = $match[1];
                }
                continue;
            }
            if (trim($line) === '') {
                $tagged = false;
            }
        }

        self::assertSame([], $untagged, 'Variables without a [REQUIRED]/[optional] tag: ' . implode(', ', $untagged));
    }

    public function testTemplateContainsNoRealValue(): void
    {
        $sensitive = ['JWT_TOKEN', 'DB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'ADMIN_PASSWORD', 'ADMIN_EMAIL'];
        foreach ($sensitive as $name) {
            self::assertMatchesRegularExpression(
                '/^' . $name . '=$/m',
                $this->envExample(),
                $name . ' must stay empty in the template',
            );
        }
        self::assertMatchesRegularExpression('/^AUDIT_LOG_HMAC_KEYS="\{\}"$/m', $this->envExample());
        self::assertMatchesRegularExpression('/^BYOK_KEK_KEYRING="\{\}"$/m', $this->envExample());
    }

    /** @return array<string, string> */
    private function documentedVariables(): array
    {
        preg_match_all('/^#?\s*([A-Z][A-Z0-9_]+)=/m', $this->envExample(), $matches);

        return array_fill_keys($matches[1], '');
    }

    /** @return array<string, list<string>> */
    private function variablesReadByTheCode(): array
    {
        $root = dirname(__DIR__, 3);
        $variables = [];

        foreach (self::SOURCES as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root . '/' . $directory, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if (!in_array($file->getExtension(), ['php', ''], true)) {
                    continue;
                }
                $contents = (string) file_get_contents($file->getPathname());
                if (!str_starts_with($contents, '<?php')) {
                    continue;
                }
                preg_match_all(self::READ_PATTERN, $contents, $matches, PREG_SET_ORDER);
                foreach ($matches as $match) {
                    $name = $match[1] !== '' ? $match[1] : ($match[2] !== '' ? $match[2] : $match[3]);
                    $variables[$name][] = $directory;
                }
            }
        }

        ksort($variables);

        return array_map(static fn (array $files): array => array_values(array_unique($files)), $variables);
    }

    private function envExample(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/.env.example');
    }
}
