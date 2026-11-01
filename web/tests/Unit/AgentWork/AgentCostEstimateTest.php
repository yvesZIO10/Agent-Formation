<?php

declare(strict_types=1);

namespace Tests\Unit\AgentWork;

use Ai\Infrastructure\Services\CostCalculator;
use AgentWork\Application\MissionPreparations;
use AgentWork\Infrastructure\Persistence\AgentWorkSchema;
use AgentWork\Infrastructure\Persistence\MissionStore;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use PHPUnit\Framework\TestCase;

/**
 * 24/09 : l'estimation annonçait 1599 crédits pour des exécutions qui en
 * coûtaient 44 à 154. Elle compte désormais le cache, puis l'historique réel.
 */
final class AgentCostEstimateTest extends TestCase
{
    /** Tarifs réels de « Rapports (Claude) » (Sonnet, crédits par jeton). */
    private const CREDITS = ['input' => 0.0022, 'cached_input' => 0.00022, 'output' => 0.011, 'web_search' => 11, 'cache_write_5m' => 0.00275];

    public function testTheContextReadAgainIsPricedAtTheCacheRate(): void
    {
        $withCache = CostCalculator::estimateAgentMission(self::CREDITS, 6000, false);
        $withoutCache = CostCalculator::estimateAgentMission(array_diff_key(self::CREDITS, ['cached_input' => 1]), 6000, false);

        self::assertLessThan($withoutCache / 2, $withCache);
    }

    public function testThreeRealRunsReplaceTheCalculationByTheHighestOfThem(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $schema = new Schema();
        AgentWorkSchema::addTo($schema);
        foreach ($schema->toSql($db->getDatabasePlatform()) as $sql) { $db->executeStatement($sql); }
        $store = new MissionStore($db);
        $definition = ['id' => 'agent-1', 'definition' => ['instructions' => 'Rédige.'],
            'execution_profile' => ['profile' => ['credits' => self::CREDITS, 'environment' => ['type' => 'anthropic_hosted']]]];
        $run = fn (string $key, string $agent, string $status, ?float $charged) => $store->create('mission', 'ws', 'owner', $key,
            ['configuration' => ['agent_definition_id' => $agent], 'charged_credits' => $charged], status: $status);

        $run('a', 'agent-1', 'succeeded', 88);
        $run('b', 'agent-1', 'succeeded', 44);
        $calculated = MissionPreparations::estimate($definition, 'Résume mes e-mails.', $store);
        self::assertGreaterThan(154, $calculated, 'Deux exécutions ne suffisent pas : le calcul reste.');

        $run('c', 'agent-1', 'succeeded', 154);
        $run('d', 'agent-1', 'cancelled', 100);
        $run('e', 'agent-2', 'succeeded', 1000);
        // Ni l'exécution arrêtée, ni celle d'un autre Agent.
        self::assertSame(154.0, MissionPreparations::estimate($definition, 'Résume mes e-mails.', $store));
    }
}
