<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;

use Doctrine\Migrations\Finder\GlobFinder;
use PHPUnit\Framework\TestCase;

final class MysqlMigrationDiscoveryTest extends TestCase
{
    public function testConfiguredNamespaceDiscoversEveryAgentWorkMigration(): void
    {
        $root = dirname(__DIR__, 3);
        $versions = (new GlobFinder())->findMigrations($root . '/migrations/mysql', 'Migrations\\MySql');
        foreach (['46600', '46610', '46620', '46630'] as $version) {
            self::assertContains('Migrations\\MySql\\Version' . $version, $versions);
        }
    }
}
