<?php

declare(strict_types=1);

namespace Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;

/**
 * US-150: the code owners file names every critical area, points to paths
 * that exist and never leaves a rule without an owner.
 */
final class CodeOwnersContractTest extends TestCase
{
    private const ZONES = [
        'Infrastructure',
        'Migrations',
        'Intelligence artificielle',
        'Paiements',
        'Authentification',
        'Privacy',
        'Stockage',
        'Securite',
    ];

    public function testEveryCriticalAreaOfTheAuditPlanIsNamed(): void
    {
        foreach (self::ZONES as $zone) {
            self::assertMatchesRegularExpression(
                '/^# --- ' . preg_quote($zone, '/') . ' /m',
                $this->source(),
                'Area missing from CODEOWNERS: ' . $zone,
            );
        }
    }

    public function testEveryRulePointsToAnExistingPathAndHasAnOwner(): void
    {
        $rules = $this->rules();
        self::assertGreaterThan(25, count($rules));

        foreach ($rules as [$pattern, $owners]) {
            self::assertNotSame([], $owners, $pattern . ' has no owner');
            foreach ($owners as $owner) {
                self::assertMatchesRegularExpression('#\A@[A-Za-z0-9-]+(/[A-Za-z0-9._-]+)?\z#', $owner, $pattern);
            }
            if ($pattern === '*') {
                continue;
            }
            self::assertFileExists($this->root() . rtrim($pattern, '/'), $pattern . ' no longer exists');
        }
    }

    public function testWholeRepositoryHasADefaultOwner(): void
    {
        self::assertSame('*', $this->rules()[0][0]);
    }

    public function testSpecificAreasComeAfterTheBroadOnesTheyRefine(): void
    {
        // The last matching rule wins: privacy must follow the user module.
        $patterns = array_column($this->rules(), 0);

        self::assertGreaterThan(
            array_search('/src/User/', $patterns, true),
            array_search('/src/User/Infrastructure/Privacy/', $patterns, true),
        );
    }

    /** @return list<array{string, list<string>}> Pattern, then its owners. */
    private function rules(): array
    {
        $rules = [];
        foreach (explode("\n", $this->source()) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = preg_split('/\s+/', $line) ?: [];
            $rules[] = [(string) array_shift($parts), array_values($parts)];
        }

        return $rules;
    }

    private function source(): string
    {
        $source = file_get_contents($this->root() . '/.github/CODEOWNERS');
        self::assertIsString($source);

        return $source;
    }

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }
}
