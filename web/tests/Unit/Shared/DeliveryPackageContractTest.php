<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-170: the delivery archives leave out secrets, user files, runtime
 * state and installed dependencies. The rules live in .gitattributes, so
 * "git archive" applies them without any script; the script then refuses
 * an archive that still holds forbidden content (C2-24: proven by running
 * it on a throwaway repository).
 */
final class DeliveryPackageContractTest extends TestCase
{
    private const EXCLUDED = [
        '.env', '.env.*', 'public/uploads/**', 'var/**', 'node_modules/', 'vendor/',
        '._*', '.DS_Store', 'empreinte_output/',
    ];

    private const KEPT = ['.env.example', 'public/uploads/.htaccess', 'var/.htaccess'];

    /** Files that must never reach a delivery, with the content they hold in the throwaway repository. */
    private const FORBIDDEN_FILES = [
        '.env' => 'SECRET=1',
        '.env.local' => 'SECRET=2',
        'vendor/autoload.php' => '<?php',
        'node_modules/left-pad/index.js' => 'module.exports = 1;',
        'var/cache/app.cache' => 'cache',
        'public/uploads/photo.png' => 'png',
        'empreinte_output/rapport.md' => 'audit',
        '._resource-fork' => 'fork',
        'src/._Hidden.php' => 'fork',
        'docs/.DS_Store' => 'finder',
    ];

    private ?string $repository = null;

    protected function tearDown(): void
    {
        if ($this->repository !== null) {
            $this->removeDirectory($this->repository);
        }
    }

    public function testEveryExclusionOfTheAuditPlanIsDeclared(): void
    {
        $rules = $this->rules();

        foreach (self::EXCLUDED as $pattern) {
            self::assertSame('export-ignore', $rules[$pattern] ?? null, $pattern . ' is not export-ignored');
        }
    }

    public function testTemplateAndWebServerRulesStayInTheArchive(): void
    {
        $rules = $this->rules();

        foreach (self::KEPT as $pattern) {
            self::assertSame('-export-ignore', $rules[$pattern] ?? null, $pattern . ' must stay in the archive');
        }
    }

    public function testNothingThatMustStayOutIsTracked(): void
    {
        $this->requireGit();
        $tracked = $this->execute(['git', 'ls-files', '-z'], $this->root());
        self::assertSame(0, $tracked['code'], 'git ls-files failed');

        foreach (explode("\0", $tracked['output']) as $path) {
            foreach (['vendor/', 'node_modules/', '.DS_Store', '._'] as $fragment) {
                self::assertFalse(
                    $fragment === '._' ? str_starts_with(basename($path), '._') : str_contains($path, $fragment),
                    $path . ' is tracked by git',
                );
            }
        }
    }

    /** C2-24: with the export rules, the archive of a repository holding forbidden files leaves them out. */
    public function testTheArchiveOfARepositoryWithTheRulesLeavesTheForbiddenFilesOut(): void
    {
        $this->requireGit();
        $repository = $this->throwawayRepository(withRules: true);

        $result = $this->archive($repository);

        self::assertSame(0, $result['code'], $result['output']);
        $entries = $this->entries((string) file_get_contents((string) glob($repository . '/dist/*.files.txt')[0]));
        foreach (array_keys(self::FORBIDDEN_FILES) as $forbidden) {
            self::assertNotContains($forbidden, $entries, $forbidden . ' reached the archive');
        }
        self::assertContains('.env.example', $entries);
        self::assertContains('src/App.php', $entries);
        $sums = (string) file_get_contents((string) glob($repository . '/dist/*.SHA256SUMS')[0]);
        self::assertStringContainsString('perimeter:core', $sums);
    }

    /** C2-24: without the export rules, the script refuses the archive and names every forbidden entry. */
    public function testTheScriptRefusesAnArchiveThatStillHoldsForbiddenContent(): void
    {
        $this->requireGit();
        $repository = $this->throwawayRepository(withRules: false);

        $result = $this->archive($repository);

        self::assertSame(1, $result['code'], 'the archive with forbidden content was accepted');
        self::assertStringContainsString('must stay out of the delivery package', $result['output']);
        $reported = $this->entries($result['output']);
        foreach (array_keys(self::FORBIDDEN_FILES) as $forbidden) {
            self::assertContains($forbidden, $reported, $forbidden . ' was not reported');
        }
        self::assertNotContains('.env.example', $reported, 'the template is allowed');
        self::assertNotContains('src/App.php', $reported);
    }

    /** @return array{code: int, output: string} */
    private function archive(string $repository): array
    {
        $script = $this->root() . '/scripts/release-archive.sh';

        return $this->execute([$script, 'HEAD', $repository . '/dist'], $repository);
    }

    /**
     * The archive entries of a listing, without the "name-version-sha/" prefix.
     *
     * @return list<string>
     */
    private function entries(string $listing): array
    {
        $entries = [];
        foreach (preg_split('/\R/', $listing) ?: [] as $line) {
            if (preg_match('#^avatawork-[^/]+/(.+)$#', trim($line), $match) === 1) {
                $entries[] = rtrim($match[1], '/');
            }
        }

        return $entries;
    }

    private function throwawayRepository(bool $withRules): string
    {
        $this->repository = sys_get_temp_dir() . '/portia-delivery-' . bin2hex(random_bytes(6));
        mkdir($this->repository, 0700);
        $files = self::FORBIDDEN_FILES + [
            'VERSION' => '9.9.9',
            '.env.example' => 'SECRET=',
            'src/App.php' => '<?php',
            'public/uploads/.htaccess' => 'Deny from all',
            'var/.htaccess' => 'Deny from all',
        ];
        if ($withRules) {
            $files['.gitattributes'] = (string) file_get_contents($this->root() . '/.gitattributes');
        }
        foreach ($files as $path => $content) {
            if (!is_dir(dirname($this->repository . '/' . $path))) {
                mkdir(dirname($this->repository . '/' . $path), 0700, true);
            }
            file_put_contents($this->repository . '/' . $path, $content);
        }
        $commands = [
            ['git', 'init', '-q'],
            ['git', 'add', '-A', '-f', '.'],
            ['git', '-c', 'user.name=t', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'throwaway'],
        ];
        foreach ($commands as $command) {
            $result = $this->execute($command, $this->repository);
            self::assertSame(0, $result['code'], $result['output']);
        }

        return $this->repository;
    }

    /**
     * @param list<string> $command
     * @return array{code: int, output: string}
     */
    private function execute(array $command, string $directory): array
    {
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $directory,
            ['PATH' => (string) getenv('PATH'), 'HOME' => $directory, 'LC_ALL' => 'C'],
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'output' => $output];
    }

    private function requireGit(): void
    {
        $git = $this->execute(['git', '--version'], sys_get_temp_dir());
        if ($git['code'] !== 0) {
            self::markTestSkipped('git is not available here');
        }
    }

    private function removeDirectory(string $directory): void
    {
        $this->execute(['rm', '-rf', '--', $directory], sys_get_temp_dir());
    }

    /** @return array<string, string> Pattern to its last export attribute. */
    private function rules(): array
    {
        $rules = [];
        foreach (explode("\n", (string) file_get_contents($this->root() . '/.gitattributes')) as $line) {
            if (preg_match('/^(\S+)\s+(-?export-ignore)\s*$/', trim($line), $match) === 1) {
                $rules[$match[1]] = $match[2];
            }
        }

        return $rules;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
