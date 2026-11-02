<?php

declare(strict_types=1);

namespace Tests\Unit\Option;

use Option\Application\OptionSecretPolicy;
use Option\Application\OptionViewDataSanitizer;
use PHPUnit\Framework\TestCase;

final class OptionViewDataSanitizerTest extends TestCase
{
    public function testItHashesIntercomIdentityWithRawSecretThenRedactsIt(): void
    {
        $secret = 'intercom-identity-secret';
        $userId = '0190d135-5d3f-72ad-b3af-fefdd4c70a01';
        $sanitizer = new OptionViewDataSanitizer(new OptionSecretPolicy());

        $result = $sanitizer->sanitize([
            'option' => [
                'script_tags' => [
                    'intercom' => [
                        'is_enabled' => true,
                        'verification_is_enabled' => true,
                        'app_id' => 'public-app-id',
                        'secret_key' => $secret,
                    ],
                ],
            ],
        ], $userId);

        self::assertSame(
            hash_hmac('sha256', $userId, $secret),
            $result['intercom_user_hash']
        );
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $result['option_map']['option']['script_tags']['intercom']['secret_key']
        );
        self::assertSame(
            'public-app-id',
            $result['option_map']['option']['script_tags']['intercom']['app_id']
        );
        self::assertStringNotContainsString(
            $secret,
            json_encode($result, JSON_THROW_ON_ERROR)
        );
    }

    public function testItDoesNotCreateHashWithoutAuthenticatedUser(): void
    {
        $sanitizer = new OptionViewDataSanitizer(new OptionSecretPolicy());
        $result = $sanitizer->sanitize([
            'option' => [
                'script_tags' => [
                    'intercom' => [
                        'is_enabled' => true,
                        'verification_is_enabled' => true,
                        'secret_key' => 'real-secret',
                    ],
                ],
            ],
        ]);

        self::assertNull($result['intercom_user_hash']);
        self::assertSame(
            OptionSecretPolicy::SENTINEL,
            $result['option_map']['option']['script_tags']['intercom']['secret_key']
        );
    }

    public function testItSuppressesLegacyActiveUploadsFromBrowserViewData(): void
    {
        $sanitizer = new OptionViewDataSanitizer(new OptionSecretPolicy());

        $result = $sanitizer->sanitize([
            'option' => [
                'features' => [
                    'chat' => [
                        'avatar' => '/uploads/01996229-fa7a-732a-940a-6db8051b5328.svg',
                    ],
                ],
                'trusted_asset' => '/assets/avatawork.svg',
                'remote_asset' => 'https://cdn.example.test/uploads/logo.svg',
            ],
        ]);

        self::assertNull(
            $result['option_map']['option']['features']['chat']['avatar']
        );
        self::assertSame(
            '/assets/avatawork.svg',
            $result['option_map']['option']['trusted_asset']
        );
        self::assertSame(
            'https://cdn.example.test/uploads/logo.svg',
            $result['option_map']['option']['remote_asset']
        );
    }
}
