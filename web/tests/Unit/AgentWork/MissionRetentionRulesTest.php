<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Application\MissionRetentionRules;
use PHPUnit\Framework\TestCase;
final class MissionRetentionRulesTest extends TestCase
{
    public function testUnknownDurationsStayUnknownAndPreventProduction(): void
    {
        $resolved = MissionRetentionRules::resolve([], 'workspace', null);
        self::assertNull($resolved['categories']['traces']['days']);
        $this->expectExceptionMessage('retention_policy_version_required');
        MissionRetentionRules::requireComplete($resolved);
    }
    public function testWorkspaceCannotRelaxOfferMinimum(): void
    {
        $policy = ['platform' => ['traces' => ['minimum_days' => 2, 'days' => 10, 'workspace_override_allowed' => true]],
            'offers' => ['offer' => ['traces' => ['minimum_days' => 5]]], 'workspaces' => ['ws' => ['traces' => ['days' => 3]]]];
        $this->expectExceptionMessage('retention_duration_conflict:traces');
        MissionRetentionRules::resolve($policy, 'ws', 'offer');
    }
    public function testPoliciesRemainIndependentAndExplicit(): void
    {
        $policy = ['version' => 'test-policy', 'platform' => []];
        foreach (MissionRetentionRules::CATEGORIES as $i => $category) { $policy['platform'][$category] = ['days' => $i + 1]; }
        $resolved = MissionRetentionRules::resolve($policy, 'ws', null);
        MissionRetentionRules::requireComplete($resolved);
        self::assertSame([1, 2, 3, 4], array_column($resolved['categories'], 'days'));
        $mission = ['created_at' => 100, 'payload' => ['finished_at' => 200, 'retention' => ['categories' => ['accounting' => ['minimum_days' => 2]]]]];
        $this->expectExceptionMessage('retention_minimum_not_reached:accounting');
        MissionRetentionRules::assertMinimum($mission, 'accounting', 201);
    }
}
