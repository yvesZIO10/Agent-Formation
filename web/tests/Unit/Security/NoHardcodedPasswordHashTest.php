<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Security contract (US-020 / US-021): no password hash may be committed in
 * the application code. A hardcoded bcrypt or Argon2 hash is either a hidden
 * credential or a timing decoy whose plaintext is public; both are forbidden.
 */
final class NoHardcodedPasswordHashTest extends TestCase
{
    private const DIRECTORIES = ['src', 'bootstrap', 'config', 'helpers', 'scripts'];

    private const PATTERN = '/\$2[aby]\$\d{2}\$[.\/A-Za-z0-9]{53}|\$argon2(?:i|id|d)\$/';

    public function testApplicationCodeContainsNoPasswordHashLiteral(): void
    {
        $root = dirname(__DIR__, 3);
        $offenders = [];

        foreach (self::DIRECTORIES as $directory) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $root . '/' . $directory,
                    RecursiveDirectoryIterator::SKIP_DOTS,
                ),
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $contents = (string) file_get_contents($file->getPathname());
                if (preg_match(self::PATTERN, $contents) === 1) {
                    $offenders[] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }

        self::assertSame(
            [],
            $offenders,
            'Password hash literals found in application code: '
                . implode(', ', $offenders),
        );
    }

    public function testPatternDetectsBcryptAndArgonHashes(): void
    {
        self::assertSame(1, preg_match(
            self::PATTERN,
            'x = "' . password_hash('probe', PASSWORD_BCRYPT, ['cost' => 4]) . '"',
        ));
        self::assertSame(1, preg_match(
            self::PATTERN,
            '$argon2id$v=19$m=65536,t=4,p=1$c29tZXNhbHQ$hash',
        ));
        self::assertSame(0, preg_match(self::PATTERN, 'password_hash($value, PASSWORD_DEFAULT)'));
    }
}
