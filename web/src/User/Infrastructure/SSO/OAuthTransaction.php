<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use DateTimeImmutable;
use InvalidArgumentException;
use Shared\Domain\ValueObjects\Id;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;

final class OAuthTransaction
{
    public const INTENT_LOGIN = 'login';
    public const INTENT_LINK = 'link';
    public const INTENT_ENTERPRISE_ONBOARDING = 'enterprise_onboarding';
    public const INTENT_GRAPH_CONNECT = 'graph_connect';
    public const INTENT_WORKSPACE_MICROSOFT_SETUP = 'workspace_microsoft_setup';

    public function __construct(
        public readonly string $state,
        public readonly string $provider,
        public readonly string $codeVerifier,
        public readonly string $codeChallenge,
        public readonly ?string $nonce,
        public readonly string $browserBinding,
        public readonly DateTimeImmutable $expiresAt,
        public readonly string $intent = self::INTENT_LOGIN,
        public readonly ?Id $linkUserId = null,
        public readonly ?Id $expectedWorkspaceId = null,
        public readonly ?MicrosoftTenantId $expectedTenantId = null,
        public readonly ?string $context = null,
    ) {
        if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $provider)) {
            throw new InvalidArgumentException('Invalid OAuth provider identifier.');
        }

        if (!in_array($intent, [
            self::INTENT_LOGIN,
            self::INTENT_LINK,
            self::INTENT_ENTERPRISE_ONBOARDING,
            self::INTENT_GRAPH_CONNECT,
            self::INTENT_WORKSPACE_MICROSOFT_SETUP,
        ], true)) {
            throw new InvalidArgumentException('Invalid OAuth transaction intent.');
        }

        if ($intent === self::INTENT_LINK && $linkUserId === null) {
            throw new InvalidArgumentException('OAuth link transactions require a user.');
        }
        if ($linkUserId !== null && !in_array($intent, [
            self::INTENT_LINK,
            self::INTENT_GRAPH_CONNECT,
            self::INTENT_WORKSPACE_MICROSOFT_SETUP,
            self::INTENT_ENTERPRISE_ONBOARDING,
        ], true)) {
            throw new InvalidArgumentException('This OAuth intent cannot bind a user.');
        }

        if (
            in_array($intent, [self::INTENT_ENTERPRISE_ONBOARDING, self::INTENT_GRAPH_CONNECT], true)
            && ($expectedWorkspaceId === null || $expectedTenantId === null)
        ) {
            throw new InvalidArgumentException('Enterprise onboarding requires workspace and tenant bindings.');
        }
        if (
            $intent === self::INTENT_WORKSPACE_MICROSOFT_SETUP
            && ($expectedWorkspaceId === null || $linkUserId === null || $expectedTenantId !== null)
        ) {
            throw new InvalidArgumentException('Workspace Microsoft setup requires an owner and workspace discovery binding.');
        }
    }

    public function isAccountLink(): bool
    {
        return $this->intent === self::INTENT_LINK;
    }
}
