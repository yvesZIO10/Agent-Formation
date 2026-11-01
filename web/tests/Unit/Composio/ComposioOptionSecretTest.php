<?php

declare(strict_types=1);

namespace Tests\Unit\Composio;

use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The Composio key is protected by nothing more than the name of its option
 * leaf: `api_key` is on the secret list, so masking on display, restoration
 * on save and encryption at rest all happen without a line of Composio code.
 *
 * Renaming that field would silently turn the key into a plain option shown
 * in an admin form. This test is what makes that rename fail loudly.
 */
final class ComposioOptionSecretTest extends TestCase
{
    public function testTheApiKeyNeverReachesAView(): void
    {
        $masked = (new OptionSecretPolicy())->mask([
            'option' => [
                'composio' => [
                    'api_key' => 'cmp_live_7f3d9b21',
                ],
            ],
        ]);

        $this->assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['composio']['api_key'],
        );
    }

    public function testAnUnsetKeyIsNotDisguisedAsAConfiguredOne(): void
    {
        $masked = (new OptionSecretPolicy())->mask([
            'option' => ['composio' => ['api_key' => '']],
        ]);

        $this->assertSame('', $masked['option']['composio']['api_key']);
    }

    public function testSavingTheFormBackDoesNotOverwriteTheKeyWithItsMask(): void
    {
        $policy = new OptionSecretPolicy();

        $restored = $policy->preserveSubmittedSecrets(
            ['composio' => ['api_key' => OptionSecretPolicy::SENTINEL]],
            ['composio' => ['api_key' => 'cmp_live_7f3d9b21']],
        );

        $this->assertSame('cmp_live_7f3d9b21', $restored['composio']['api_key']);
    }

    public function testClearingTheFieldStillTurnsComposioOff(): void
    {
        $policy = new OptionSecretPolicy();

        $restored = $policy->preserveSubmittedSecrets(
            ['composio' => ['api_key' => '']],
            ['composio' => ['api_key' => 'cmp_live_7f3d9b21']],
        );

        $this->assertSame('', $restored['composio']['api_key']);
    }

    public function testANewKeyReplacesTheStoredOne(): void
    {
        $policy = new OptionSecretPolicy();

        $restored = $policy->preserveSubmittedSecrets(
            ['composio' => ['api_key' => 'cmp_live_replacement']],
            ['composio' => ['api_key' => 'cmp_live_7f3d9b21']],
        );

        $this->assertSame('cmp_live_replacement', $restored['composio']['api_key']);
    }

    /** The base URL is not a secret and must stay readable in the admin. */
    public function testTheBaseUrlIsNotTreatedAsASecret(): void
    {
        $masked = (new OptionSecretPolicy())->mask([
            'option' => ['composio' => ['base_url' => 'http://127.0.0.1:9001']],
        ]);

        $this->assertSame(
            'http://127.0.0.1:9001',
            $masked['option']['composio']['base_url'],
        );
    }
}
