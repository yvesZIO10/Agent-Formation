<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Adbar\Dot;
use Agent\Application\WorkstationSupervision;
use Ai\Application\AiModels;
use Ai\Domain\Entities\AiModelEntity;
use Laminas\Diactoros\Response\JsonResponse as DiactorosJsonResponse;
use Learning\Application\ComposioConnector;
use Option\Application\OptionSecretPolicy;
use Option\Infrastructure\OptionResolver;
use ReflectionProperty;
use Tests\Support\FakeGuardedClient;
use User\Domain\ValueObjects\Role;

/**
 * Verifies unified configuration across all 3 spaces:
 * 1. Super-Admin (`/admin/api/options`, `/admin/api/settings`, `/admin/api/status`, `/admin/api/dashboard`, `/admin/api/options/composio/test`)
 * 2. Company workspace (`/api/workspaces/{id}/webinar-defaults` + inheritance in `Webinars::create()`)
 * 3. User account (`/api/account` preferences + `api_keys_enabled` gating)
 */
final class UnifiedSettingsConfigurationTest extends AgentTestCase
{
    public function testAdminCompanyAndUserSettingsEndToEnd(): void
    {
        $admin = $this->user('super-settings@test.local');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $creator = $this->c->creator;
        $owner = $this->c->owner;
        $learner = $this->c->learner;
        $wsId = $this->c->id();

        // 1. Non-admin cannot reach Composio test endpoint (Admin middleware rejects with 401/403).
        self::assertContains($this->request('POST', '/admin/api/options/composio/test', $owner)->getStatusCode(), [401, 403]);

        // 2. Super-Admin saves Composio key, agent supervision thresholds, webinar defaults, OpenRouter music model, GPT-Live model & API keys flag.
        $saved = $this->request('POST', '/admin/api/options', $admin, [
            'composio' => ['api_key' => 'cmp_live_secret_xyz'],
            'agent' => [
                'store_url' => 'https://apps.microsoft.com/detail/test-agent',
                'target_version' => '1.4.0',
                'offline_alert_minutes' => 25,
                'consecutive_failures_alert' => 4,
            ],
            'webinar' => [
                'default_voice' => 'sillage',
                'default_duration_min' => 45,
                'default_timezone' => 'Africa/Abidjan',
            ],
            'openrouter' => [
                'music_model' => 'google/lyria-3-pro-preview',
            ],
            'openai' => [
                'api_key' => 'sk-proj-real-openai-key-test',
                'live_model' => 'gpt-live-1.1',
                'live_brain' => 'gpt-6-luna',
            ],
            'features' => [
                'api' => ['is_enabled' => '1'],
                'admin_api' => ['is_enabled' => '1'],
            ],
        ]);
        self::assertSame(204, $saved->getStatusCode(), (string) $saved->getBody());

        // Regression test: saving a sibling field while submitting `__SECRET_CONFIGURED__` MUST preserve the real key
        // even after RequestBodyParserMiddleware converts nested arrays to stdClass!
        $resolverForCheck = $this->service(OptionResolver::class);
        (new ReflectionProperty(OptionResolver::class, 'isRetrieved'))->setValue($resolverForCheck, false);
        (new ReflectionProperty(OptionResolver::class, 'map'))->setValue($resolverForCheck, new Dot());

        $resaved = $this->request('POST', '/admin/api/options', $admin, [
            'openai' => [
                'api_key' => OptionSecretPolicy::SENTINEL,
                'live_voice' => 'marin',
            ],
        ]);
        self::assertSame(204, $resaved->getStatusCode(), (string) $resaved->getBody());
        (new ReflectionProperty(OptionResolver::class, 'isRetrieved'))->setValue($resolverForCheck, false);
        (new ReflectionProperty(OptionResolver::class, 'map'))->setValue($resolverForCheck, new Dot());
        self::assertSame('sk-proj-real-openai-key-test', $resolverForCheck->resolve('option.openai.api_key'));
        self::assertSame('marin', $resolverForCheck->resolve('option.openai.live_voice'));

        // Invalid thresholds are cleanly rejected with 422.
        self::assertSame(422, $this->request('POST', '/admin/api/options', $admin, [
            'agent' => ['offline_alert_minutes' => 1],
        ])->getStatusCode());
        self::assertSame(422, $this->request('POST', '/admin/api/options', $admin, [
            'webinar' => ['default_voice' => 'unknown_voice'],
        ])->getStatusCode());

        // Refresh OptionResolver in-process cache (each production HTTP request starts fresh).
        $resolver = $this->service(OptionResolver::class);
        $resolverRetrievedProp = new ReflectionProperty(OptionResolver::class, 'isRetrieved');
        $resolverMapProp = new ReflectionProperty(OptionResolver::class, 'map');
        $composio = $this->service(ComposioConnector::class);
        $composioKeyProp = new ReflectionProperty(ComposioConnector::class, 'apiKey');
        $composioHttpProp = new ReflectionProperty(ComposioConnector::class, 'http');
        $origComposioKey = $composioKeyProp->getValue($composio);
        $origComposioHttp = $composioHttpProp->getValue($composio);

        $supervision = $this->service(WorkstationSupervision::class);
        $supTargetProp = new ReflectionProperty(WorkstationSupervision::class, 'optionTargetVersion');
        $supOfflineProp = new ReflectionProperty(WorkstationSupervision::class, 'optionOfflineAlertMinutes');
        $supFailureProp = new ReflectionProperty(WorkstationSupervision::class, 'optionFailureAlert');
        $origSupTarget = $supTargetProp->getValue($supervision);
        $origSupOffline = $supOfflineProp->getValue($supervision);
        $origSupFailure = $supFailureProp->getValue($supervision);

        try {
            $resolverRetrievedProp->setValue($resolver, false);
            $resolverMapProp->setValue($resolver, new Dot());

            // SettingsApi masks `composio.api_key` and never leaks plaintext secret.
            $settingsRes = $this->request('GET', '/admin/api/settings', $admin);
            self::assertSame(200, $settingsRes->getStatusCode());
            $settingsBody = (string) $settingsRes->getBody();
            self::assertStringNotContainsString('cmp_live_secret_xyz', $settingsBody);
            $settingsJson = $this->json($settingsRes);
            self::assertSame(OptionSecretPolicy::SENTINEL, $settingsJson['options']['composio']['api_key']);
            self::assertSame('1.4.0', $settingsJson['options']['agent']['target_version']);
            self::assertSame('google/lyria-3-pro-preview', $settingsJson['options']['openrouter']['music_model']);

            // Composio live test endpoint returns clean structured verification using fake HTTP client.
            $composioKeyProp->setValue($composio, 'cmp_live_secret_xyz');
            $composioHttpProp->setValue($composio, new FakeGuardedClient([
                new DiactorosJsonResponse(['items' => []], 200),
            ]));
            $testRes = $this->request('POST', '/admin/api/options/composio/test', $admin);
            self::assertSame(200, $testRes->getStatusCode());
            $testData = $this->json($testRes)['data'];
            self::assertTrue($testData['ok']);
            self::assertSame(200, $testData['http_status']);

            // Admin status & dashboard report integrations & workstations cleanly.
            $statusRes = $this->request('GET', '/admin/api/status', $admin);
            self::assertSame(200, $statusRes->getStatusCode());
            $statusJson = $this->json($statusRes);
            self::assertArrayHasKey('integrations', $statusJson);
            self::assertArrayHasKey('workstations', $statusJson);
            self::assertTrue($statusJson['integrations']['composio']);

            $dashRes = $this->request('GET', '/admin/api/dashboard', $admin);
            self::assertSame(200, $dashRes->getStatusCode());
            self::assertArrayHasKey('composio', $this->json($dashRes)['setup']);
            self::assertArrayHasKey('openai', $this->json($dashRes)['setup']);
            self::assertArrayHasKey('openrouter', $this->json($dashRes)['setup']);

            // WorkstationSupervision respects configured option thresholds when instantiated with them.
            $supTargetProp->setValue($supervision, '1.4.0');
            $supOfflineProp->setValue($supervision, 25);
            $supFailureProp->setValue($supervision, 4);
            self::assertSame('1.4.0', $supervision->targetAgentVersion());
            self::assertSame(25, $supervision->offlineAlertMinutes());
            self::assertSame(4, $supervision->consecutiveFailuresThreshold());
        } finally {
            $composioKeyProp->setValue($composio, $origComposioKey);
            $composioHttpProp->setValue($composio, $origComposioHttp);
            $supTargetProp->setValue($supervision, $origSupTarget);
            $supOfflineProp->setValue($supervision, $origSupOffline);
            $supFailureProp->setValue($supervision, $origSupFailure);
            $resolverRetrievedProp->setValue($resolver, false);
            $resolverMapProp->setValue($resolver, new Dot());
        }

        // 3. Company workspace webinar defaults: learner refused (403), invalid rejected (422), owner saves & webinars inherit.
        self::assertSame(403, $this->request('PUT', "/api/workspaces/{$wsId}/webinar-defaults", $learner, [
            'voice' => 'marin',
        ])->getStatusCode());
        self::assertSame(422, $this->request('PUT', "/api/workspaces/{$wsId}/webinar-defaults", $owner, [
            'cta_url' => 'javascript:alert(1)',
        ])->getStatusCode());

        $saveWd = $this->request('PUT', "/api/workspaces/{$wsId}/webinar-defaults", $owner, [
            'voice' => 'marin',
            'duration_min' => 50,
            'timezone' => 'Africa/Dakar',
            'presenter_instructions' => 'Toujours citer notre garantie ISO 27001.',
            'cta_label' => 'Demander un essai',
            'cta_url' => 'https://example.com/essai',
        ]);
        self::assertSame(200, $saveWd->getStatusCode(), (string) $saveWd->getBody());
        $wd = $this->json($saveWd)['data'];
        self::assertSame('marin', $wd['voice']);
        self::assertSame(50, $wd['duration_min']);

        // Updating general appearance preserves webinar_defaults without wiping them.
        self::assertSame(200, $this->request('PUT', "/api/workspaces/{$wsId}/appearance", $owner, [
            'accent' => '#1d4b3e',
            'welcome' => 'Bienvenue !',
        ])->getStatusCode());
        $wsRes = $this->request('GET', "/api/workspaces/{$wsId}", $owner);
        self::assertSame(200, $wsRes->getStatusCode());
        self::assertSame('marin', $this->json($wsRes)['webinar_defaults']['voice']);

        // Creating a webinar without specifying voice/duration/timezone/instructions/CTA inherits company defaults!
        $wbRes = $this->request('POST', "/api/workspaces/{$wsId}/webinars", $creator, [
            'title' => 'Webinaire avec défauts entreprise',
        ]);
        self::assertSame(201, $wbRes->getStatusCode(), (string) $wbRes->getBody());
        $wb = $this->json($wbRes)['data'];
        self::assertSame('marin', $wb['voice']);
        self::assertSame(50, $wb['duration_min']);
        self::assertSame('Africa/Dakar', $wb['timezone']);
        self::assertSame('Toujours citer notre garantie ISO 27001.', $wb['presenter_instructions']);
        self::assertSame('Demander un essai', $wb['cta']['label']);
        self::assertSame('https://example.com/essai', $wb['cta']['url']);

        // 4. User account preferences persistence (default creation mode & theme) + reset + api_keys_enabled flag.
        $prefRes = $this->request('PUT', '/api/account', $creator, [
            'preferences' => [
                'theme' => 'dark',
                'default_creation_mode' => 'webinar',
            ],
        ]);
        self::assertSame(200, $prefRes->getStatusCode(), (string) $prefRes->getBody());
        $accRes = $this->request('GET', '/api/account', $creator);
        self::assertSame(200, $accRes->getStatusCode());
        $acc = $this->json($accRes);
        self::assertSame('webinar', $acc['preferences']['default_creation_mode']);
        self::assertSame('dark', $acc['preferences']['theme']);
        self::assertArrayHasKey('api_keys_enabled', $acc);

        // Clearing default_creation_mode back to null preserves theme while dropping creation mode.
        self::assertSame(200, $this->request('PUT', '/api/account', $creator, [
            'preferences' => [
                'default_creation_mode' => null,
            ],
        ])->getStatusCode());
        $accAfter = $this->json($this->request('GET', '/api/account', $creator));
        self::assertSame('dark', $accAfter['preferences']['theme']);
        self::assertArrayNotHasKey('default_creation_mode', $accAfter['preferences']);
    }

    public function testTheAdviserIsStrongerThanTheModelItAdvises(): void
    {
        $admin = $this->user('super-adviser@test.local');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $save = fn(string $key): int => $this->request('POST', '/admin/api/options', $admin, ['ai' => ['model_advisor' => $key]])->getStatusCode();
        self::assertSame(422, $save('claude-haiku-5-5'), 'the lightest advises nobody');
        self::assertSame(422, $save('claude-opus-9'), 'only a model of the platform');
        self::assertSame(204, $save('claude-sonnet-5-5'));
        self::assertSame(204, $save('none'));
        self::assertSame(204, $save('auto'));

        $models = $this->service(AiModels::class);
        $adviser = static fn(string $of, string $choice = ''): ?string => $models->adviserOf($models->find('anthropic', $of), $choice)?->getModelKey();
        self::assertSame('claude-opus-5-5', $adviser('claude-haiku-5-5'), 'by default, the newest Opus');
        self::assertSame('claude-fable-5-2', $adviser('claude-opus-5-5', 'claude-fable-5-2'));
        self::assertNull($adviser('claude-opus-5-5'), 'an Opus does not ask an Opus');
        self::assertNull($adviser('claude-sonnet-5-5', 'claude-sonnet-5-5'));
        self::assertNull($adviser('claude-haiku-5-5', 'none'));
        $models->find('anthropic', 'claude-opus-5-5')->configure(null, null, false, null, null, 30);
        $this->em()->flush();
        self::assertNull($adviser('claude-haiku-5-5'), 'turned off, it is not asked');
        self::assertNull($models->adviserOf(new AiModelEntity('openrouter', 'openai/gpt-test', 'llm', 'GPT', [])), 'only between models of the same provider');
    }

    public function testWebinarDurationRespectsLiveSessionSixtyMinuteCeiling(): void
    {
        $admin = $this->user('admin-dur@test.local');
        $admin->setRole(Role::ADMIN);
        $this->em()->flush();
        $owner = $this->c->owner;
        $wsId = $this->c->id();

        // Platform default > 60 min rejected.
        $resAdmin = $this->request('POST', '/admin/api/options', $admin, [
            'webinar' => [
                'default_duration_min' => 90,
            ],
        ]);
        self::assertSame(422, $resAdmin->getStatusCode());

        // Company default > 60 min rejected.
        $resCompany = $this->request('PUT', "/api/workspaces/{$wsId}/webinar-defaults", $owner, [
            'duration_min' => 120,
        ]);
        self::assertSame(422, $resCompany->getStatusCode());

        // Webinar creation > 60 min rejected, while 60 min succeeds.
        $resTooLong = $this->request('POST', "/api/workspaces/{$wsId}/webinars", $owner, [
            'title' => 'Webinaire trop long',
            'duration_min' => 75,
        ]);
        self::assertSame(422, $resTooLong->getStatusCode());

        $resOk = $this->request('POST', "/api/workspaces/{$wsId}/webinars", $owner, [
            'title' => 'Webinaire 60 min',
            'duration_min' => 60,
            'timezone' => 'Africa/Abidjan',
        ]);
        self::assertSame(201, $resOk->getStatusCode());
        $created = $this->json($resOk)['data'];
        self::assertSame(60, $created['duration_min']);
        self::assertSame('Africa/Abidjan', $created['timezone']);
    }
}
