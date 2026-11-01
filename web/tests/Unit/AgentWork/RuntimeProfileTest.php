<?php
declare(strict_types=1);
namespace Tests\Unit\AgentWork;
use AgentWork\Domain\MissionException;
use AgentWork\Infrastructure\RuntimeProfile;
use AgentWork\Application\MissionBilling;
use PHPUnit\Framework\TestCase;
final class RuntimeProfileTest extends TestCase
{
    /**
     * Le formulaire guidé publie désormais des écritures. Leur forme doit
     * passer la même porte que celle d'un profil collé à la main.
     */
    public function testAGuidedWriteToolIsPublishable(): void
    {
        $profile = [
            'qualified' => true,
            'instructions' => 'Travaille en français.',
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 0, 'web_search' => 0],
            'tools' => ['render_deliverable' => [
                'handler' => 'render_template',
                'label' => 'Produire un livrable depuis un modèle',
                'description' => 'Remplir un modèle de document du preset sélectionné et déposer le livrable.',
                'credits' => 4,
                'sensitive' => true,
                'parameters' => ['type' => 'object', 'properties' => [
                    'source_index' => ['type' => 'integer', 'minimum' => 0],
                    'template_id' => ['type' => 'string', 'maxLength' => 100],
                    'title' => ['type' => 'string', 'maxLength' => 200],
                    'data' => ['type' => 'object'],
                ], 'required' => ['source_index'], 'additionalProperties' => false],
            ]],
        ];
        $profile['qualification'] = ['kind' => 'real', 'passed' => true, 'evidence' => 'publication locale',
            'fingerprint' => RuntimeProfile::combination('test', $profile)];

        $published = (new RuntimeProfile(['stage' => 'recette', 'models' => ['test' => $profile]]))->model('test');

        self::assertSame('render_template', $published['tools']['render_deliverable']['handler']);
        self::assertTrue($published['tools']['render_deliverable']['sensitive']);
        // Une écriture marquée read_only serait refusée à l'exécution : le
        // formulaire guidé ne doit jamais en produire une.
        self::assertArrayNotHasKey('read_only', $published['tools']['render_deliverable']);
    }

    public function testDisabledByDefault(): void { self::assertFalse((new RuntimeProfile([]))->enabled('a')); }
    public function testLegacyRecetteFlagDoesNotQualifyACombination(): void
    {
        $this->expectExceptionMessage('model_combination_not_qualified');
        (new RuntimeProfile(['stage' => 'recette', 'models' => ['test' => ['qualified' => true]]]))->model('test');
    }
    public function testSimulationCannotUnlockRealExecution(): void
    {
        $p = ['qualified' => true];
        $p['qualification'] = ['kind' => 'simulation', 'passed' => true, 'evidence' => 'fixture', 'fingerprint' => RuntimeProfile::combination('test', $p)];
        $this->expectExceptionMessage('model_combination_not_qualified');
        (new RuntimeProfile(['stage' => 'recette', 'models' => ['test' => $p]]))->model('test');
    }
    public function testProviderAccessAloneCannotUnlockExecution(): void
    {
        $p = ['qualified' => true, 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 1, 'web_search' => 1]];
        $p['qualification'] = ['kind' => 'provider_access', 'passed' => true, 'evidence' => 'metadata', 'fingerprint' => RuntimeProfile::combination('test', $p)];
        $this->expectExceptionMessage('model_combination_not_qualified');
        (new RuntimeProfile(['stage' => 'recette', 'models' => ['test' => $p]]))->model('test');
    }
    public function testChangingEnvironmentInvalidatesTheExactCombinationProof(): void
    {
        $profile = ['qualified' => true, 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 1, 'web_search' => 1], 'environment' => ['type' => 'none']];
        $profile['qualification'] = ['passed' => true, 'evidence' => 'isolated-test', 'fingerprint' => RuntimeProfile::combination('test', $profile)];
        self::assertSame($profile, (new RuntimeProfile(['models' => ['test' => $profile]]))->model('test'));
        $profile['environment'] = ['type' => 'openai_hosted'];
        $this->expectExceptionMessage('model_combination_not_qualified');
        (new RuntimeProfile(['models' => ['test' => $profile]]))->model('test');
    }
    public function testProductionCannotStartWithoutMeasuredEvidence(): void
    {
        $p = new RuntimeProfile(['enabled' => true, 'workspace_ids' => ['a'], 'stage' => 'production',
            'max_concurrent_missions' => 1, 'worker_concurrency' => 1, 'poll_seconds' => 5, 'max_mission_seconds' => 300, 'trace_retention_days' => 1]);
        $this->expectExceptionMessage('production_qualification_required:concurrency'); $p->admit('a');
    }
    public function testUnknownTariffDoesNotBecomeFree(): void
    {
        $p = new RuntimeProfile(['models' => ['x' => ['qualified' => true, 'credits' => ['input' => 1]]]]);
        $this->expectExceptionMessage('missing_tariff:cached_input'); $p->model('x');
    }
    public function testMissingUsageStaysUnknown(): void { self::assertNull(MissionBilling::quote(null, [])); }
    /** Les réglages de l'objet `agent` que le fournisseur accepte : validés ici, pas à chaque demande. */
    public function testAgentOptionsAreValidatedAtPublication(): void
    {
        $base = ['qualified' => true, 'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 1, 'web_search' => 1]];
        $published = (new RuntimeProfile(['models' => ['x' => $base + [
            'reasoning' => ['effort' => 'high', 'summary' => 'auto'], 'text' => ['verbosity' => 'low'],
            'multi_agent' => ['enabled' => true, 'max_concurrent_subagents' => 3],
            'native_tools' => [['type' => 'web_search', 'allowed_domains' => ['legifrance.gouv.fr']], ['type' => 'programmatic_tool_calling']],
        ]]]))->model('x');
        self::assertSame('high', $published['reasoning']['effort']);
        self::assertSame(3, $published['multi_agent']['max_concurrent_subagents']);

        foreach ([
            [['reasoning' => ['effort' => 'extreme']], 'invalid_reasoning_effort'],
            [['text' => ['verbosity' => 'huge']], 'invalid_text_verbosity'],
            [['multi_agent' => ['enabled' => true, 'max_concurrent_subagents' => 0]], 'invalid_multi_agent'],
            [['native_tools' => [['type' => 'web_search', 'allowed_domains' => []]]], 'invalid_native_tool'],
        ] as [$extra, $reason]) {
            try { (new RuntimeProfile(['models' => ['x' => $base + $extra]]))->model('x'); self::fail($reason); }
            catch (MissionException $error) { self::assertSame($reason, $error->reason); }
        }
    }

    public function testNativeToolsCannotBypassTheMissionGateway(): void
    {
        $p = new RuntimeProfile(['models' => ['x' => ['qualified' => true,
            'credits' => ['input' => 1, 'cached_input' => 1, 'output' => 1, 'sandbox' => 1, 'web_search' => 1],
            'native_tools' => [['type' => 'mcp', 'server_label' => 'uncontrolled']]]]]);
        $this->expectExceptionMessage('business_tools_require_mission_gateway'); $p->model('x');
    }
    public function testCachedAndReasoningTokensAreNotCountedTwice(): void
    {
        self::assertSame(290.0, MissionBilling::quote(['input_tokens' => 100, 'input_tokens_details' => ['cached_tokens' => 20],
            'output_tokens' => 40, 'output_tokens_details' => ['reasoning_tokens' => 30]], ['input' => 2, 'cached_input' => 0.5, 'output' => 3]));
    }
    public function testEmergencyStopIsTenantScoped(): void
    {
        $p = new RuntimeProfile(['enabled' => true, 'workspace_ids' => ['a', 'b'], 'stopped_workspace_ids' => ['a']]);
        self::assertFalse($p->enabled('a')); self::assertTrue($p->enabled('b')); self::assertFalse($p->enabled('c'));
    }
}
