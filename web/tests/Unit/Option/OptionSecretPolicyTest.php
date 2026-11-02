<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use InvalidArgumentException;
use Option\Application\OptionSecretPolicy;
use PHPUnit\Framework\TestCase;

final class OptionSecretPolicyTest extends TestCase
{
    public function testItMasksConfiguredSecretsRecursivelyWithoutMaskingIdentifiers(): void
    {
        $policy = new OptionSecretPolicy();
        $masked = $policy->mask([
            'option' => [
                'openai' => [
                    'api_secret_key' => 'sk-openai-real',
                    'organization_id' => 'org_public',
                ],
                'stripe' => [
                    'live' => [
                        'secret_key' => 'sk_live_real',
                        'publishable_key' => 'pk_live_public',
                        'webhook_secret' => 'whsec_real',
                    ],
                ],
                'gcp' => [
                    'credentials' => [
                        'private_key' => 'private-key-material',
                        'private_key_id' => 'public-key-id',
                        'client_email' => 'service@example.test',
                    ],
                ],
                'model' => ['max_output_tokens' => 4096],
                'storage' => [
                    'aws_secret_access_key' => 'aws-secret-material',
                    'access_key_id' => 'AKIA-PUBLIC-ID',
                ],
                'pinecone' => [
                    'reference_key' => 'internal-reference-key-material',
                ],
            ],
        ]);

        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['openai']['api_secret_key']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['stripe']['live']['secret_key']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['stripe']['live']['webhook_secret']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['gcp']['credentials']['private_key']
        );
        self::assertSame(
            'pk_live_public',
            $masked['option']['stripe']['live']['publishable_key']
        );
        self::assertSame(
            'public-key-id',
            $masked['option']['gcp']['credentials']['private_key_id']
        );
        self::assertSame(4096, $masked['option']['model']['max_output_tokens']);
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['storage']['aws_secret_access_key']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $masked['option']['pinecone']['reference_key']
        );
        self::assertSame(
            'AKIA-PUBLIC-ID',
            $masked['option']['storage']['access_key_id']
        );

        $serialized = json_encode($masked, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('sk-openai-real', $serialized);
        self::assertStringNotContainsString('sk_live_real', $serialized);
        self::assertStringNotContainsString('whsec_real', $serialized);
        self::assertStringNotContainsString('private-key-material', $serialized);
        self::assertStringNotContainsString('aws-secret-material', $serialized);
        self::assertStringNotContainsString('internal-reference-key-material', $serialized);
    }

    public function testItPreservesCurrentSecretsAndAcceptsExplicitReplacement(): void
    {
        $policy = new OptionSecretPolicy();
        $restored = $policy->preserveSubmittedSecrets(
            [
                'stripe' => [
                    'mode' => 'live',
                    'test' => [
                        'secret_key' => OptionSecretPolicy::SENTINEL,
                        'webhook_secret' => 'hidden-in-demo',
                    ],
                    'live' => [
                        'secret_key' => 'sk_live_replacement',
                    ],
                ],
            ],
            [
                'stripe' => [
                    'mode' => 'test',
                    'test' => [
                        'secret_key' => 'sk_test_current',
                        'webhook_secret' => 'whsec_test_current',
                    ],
                    'live' => [
                        'secret_key' => 'sk_live_current',
                    ],
                ],
            ]
        );

        self::assertSame('live', $restored['stripe']['mode']);
        self::assertSame(
            'sk_test_current',
            $restored['stripe']['test']['secret_key']
        );
        self::assertSame(
            'whsec_test_current',
            $restored['stripe']['test']['webhook_secret']
        );
        self::assertSame(
            'sk_live_replacement',
            $restored['stripe']['live']['secret_key']
        );
    }

    public function testItRejectsSentinelWhenNoCurrentSecretExists(): void
    {
        $policy = new OptionSecretPolicy();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('option.openai.api_secret_key');

        $policy->preserveSubmittedSecrets(
            [
                'openai' => [
                    'api_secret_key' => OptionSecretPolicy::SENTINEL,
                ],
            ],
            []
        );
    }

    /**
     * A stored marker is not a secret, and preserveSubmittedSecrets refuses
     * to keep one. Masking it as « configured » made the screen claim a value
     * that could never be preserved: the field stayed empty, the form sent
     * the marker back, and every save was refused with nothing on the page to
     * explain it. The two sides have to agree on what counts as configured.
     */
    public function testAStoredSentinelIsNotReportedAsAConfiguredSecret(): void
    {
        $policy = new OptionSecretPolicy();

        $masked = $policy->mask([
            'composio' => ['api_key' => OptionSecretPolicy::SENTINEL],
            'openai' => ['api_key' => 'sk-real-value'],
        ]);

        self::assertSame('', $masked['composio']['api_key']);
        self::assertSame(OptionSecretPolicy::SENTINEL, $masked['openai']['api_key']);
    }

    public function testItRejectsSentinelOutsideSecretPath(): void
    {
        $policy = new OptionSecretPolicy();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('option.site.name');

        $policy->preserveSubmittedSecrets(
            ['site' => ['name' => OptionSecretPolicy::SENTINEL]],
            ['site' => ['name' => 'Avatawork']]
        );
    }
}
