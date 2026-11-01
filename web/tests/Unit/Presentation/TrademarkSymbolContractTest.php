<?php

declare(strict_types=1);

namespace Tests\Unit\Presentation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * US-165: the registered-trademark sign is never shown, since no
 * registration exists, and every use of the ™ sign is on a name that was
 * inventoried.
 */
final class TrademarkSymbolContractTest extends TestCase
{
    private const DIRECTORIES = ['resources', 'src', 'data', 'locale', 'docs', 'public/push', 'packages'];

    private const EXTENSIONS = ['php', 'twig', 'js', 'mjs', 'json', 'md', 'txt', 'html', 'yml', 'css', 'svg', 'po'];

    /** Names on which the ™ sign is used today, inventoried in US-165. */
    private const NAMES_WITH_TM = ['PromptKit™', 'PromptMaster™', 'Calendrier Social Pro™'];

    /** Not a use of the sign: a decoding table of broken encodings. */
    private const DECODING_TABLE = 'src/Preset/Application/Services/SystemPresetCatalogService.php';

    public function testRegisteredTrademarkSignIsNeverShown(): void
    {
        $found = [];
        foreach ($this->files() as $file) {
            if (preg_match('/®|&reg;|&#174;|\(R\)/u', (string) file_get_contents($file)) === 1) {
                $found[] = $file;
            }
        }

        self::assertSame([], $found, 'The ® sign claims a registration that does not exist: ' . implode(', ', $found));
    }

    public function testEveryUseOfTheTmSignIsInventoried(): void
    {
        $unknown = [];
        foreach ($this->files() as $file) {
            foreach (explode("\n", (string) file_get_contents($file)) as $number => $line) {
                if (!str_contains($line, '™') && !str_contains($line, '&trade;') && !str_contains($line, '&#8482;')) {
                    continue;
                }
                $rest = str_replace(self::NAMES_WITH_TM, '', $line);
                if (str_contains($rest, '™') || str_contains($rest, '&trade;') || str_contains($rest, '&#8482;')) {
                    $unknown[] = $file . ':' . ($number + 1);
                }
            }
        }

        self::assertSame(
            [],
            $unknown,
            'New use of the ™ sign, to add to docs/audit/remediation/US-165-trademark-symbols.md: ' . implode(', ', $unknown),
        );
    }

    /** @return list<string> Paths relative to the repository. */
    private function files(): array
    {
        $root = dirname(__DIR__, 3);
        $files = [];
        foreach (self::DIRECTORIES as $directory) {
            /** @var SplFileInfo $file */
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory)) as $file) {
                if (!in_array($file->getExtension(), self::EXTENSIONS, true)) {
                    continue;
                }
                $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
                if ($relative === self::DECODING_TABLE || str_starts_with($relative, 'docs/audit/remediation/US-16')) {
                    continue;
                }
                $files[] = $relative;
            }
        }

        return $files;
    }
}
