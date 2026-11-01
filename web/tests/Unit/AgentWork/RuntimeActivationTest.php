<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\Persistence\{AgentWorkSchema, MissionStore};
use AgentWork\Infrastructure\RuntimeProfile;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

/** L'activation, l'étape et les espaces se règlent dans l'admin, sans fichier sur le serveur (t03, lot 2). */
final class RuntimeActivationTest extends TestCase
{
    private const SPACE = '01a0c4d2-0000-7000-8000-000000000001';
    private MissionStore $store;

    protected function setUp(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $this->store = new MissionStore($db);
    }

    public function testWorkspaceIsAdmittedWithoutAnyServerFile(): void
    {
        $profile = new RuntimeProfile([], $this->store);
        self::assertFalse($profile->enabled(self::SPACE));

        $profile->configure('enabled', true, 'admin');
        $profile->configure('stage', 'recette', 'admin');
        $profile->configure('workspace_ids', [strtoupper(self::SPACE)], 'admin');

        self::assertTrue($profile->enabled(self::SPACE));
        $profile->admit(self::SPACE);
        self::assertSame(2, $profile->get('worker_concurrency'));
    }

    public function testAdminSettingWinsOverTheFileAndStopsAWorkspace(): void
    {
        $profile = new RuntimeProfile(['enabled' => true, 'stage' => 'recette', 'workspace_ids' => [self::SPACE]], $this->store);
        self::assertTrue($profile->enabled(self::SPACE));

        $profile->configure('stopped_workspace_ids', [self::SPACE], 'admin');
        self::assertFalse($profile->enabled(self::SPACE));

        $profile->configure('stopped_workspace_ids', [], 'admin');
        $profile->configure('enabled', false, 'admin');
        self::assertFalse($profile->enabled(self::SPACE));
    }

    public function testProductionIsRefusedWithoutQualification(): void
    {
        $profile = new RuntimeProfile([], $this->store);
        try {
            $profile->configure('stage', 'production', 'admin');
            self::fail('Production must require its qualification.');
        } catch (MissionException $error) {
            self::assertStringStartsWith('production_qualification_required', $error->reason);
        }
        self::assertNull($profile->get('stage'));
    }

    public function testInvalidValuesAreRefused(): void
    {
        $profile = new RuntimeProfile([], $this->store);
        foreach ([['enabled', 'yes'], ['stage', 'staging'], ['workspace_ids', ['not-a-uuid']], ['workspace_ids', 'x']] as [$key, $value]) {
            try {
                $profile->configure($key, $value, 'admin');
                self::fail($key . ' accepted an invalid value.');
            } catch (MissionException $error) {
                self::assertSame('invalid_runtime_setting', $error->reason);
            }
        }
    }
}
