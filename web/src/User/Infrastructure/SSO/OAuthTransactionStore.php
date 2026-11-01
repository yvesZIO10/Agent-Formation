<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Shared\Domain\ValueObjects\Id;
use User\Domain\Entities\UserEntity;
use User\Infrastructure\SSO\Exceptions\InvalidOAuthTransactionException;
use Microsoft\Domain\ValueObjects\MicrosoftTenantId;

class OAuthTransactionStore
{
    private const TTL_SECONDS = 600;

    public function __construct(
        private EntityManagerInterface $em,
        private int $ttlSeconds = self::TTL_SECONDS,
    ) {
        if ($this->ttlSeconds < 60 || $this->ttlSeconds > 900) {
            throw new \InvalidArgumentException('OAuth transaction TTL is out of bounds.');
        }
    }

    public function begin(
        string $provider,
        bool $withNonce,
        ?UserEntity $linkUser = null,
    ): OAuthTransaction {
        return $this->beginTransaction(
            $provider,
            $withNonce,
            $linkUser === null ? OAuthTransaction::INTENT_LOGIN : OAuthTransaction::INTENT_LINK,
            $linkUser,
        );
    }

    public function beginWorkspaceScoped(
        string $provider,
        Id $workspaceId,
        MicrosoftTenantId $expectedTenantId,
        string $intent = OAuthTransaction::INTENT_LOGIN,
        ?UserEntity $linkUser = null,
    ): OAuthTransaction {
        if (!in_array($intent, [
            OAuthTransaction::INTENT_LOGIN,
            OAuthTransaction::INTENT_ENTERPRISE_ONBOARDING,
            OAuthTransaction::INTENT_GRAPH_CONNECT,
        ], true)) {
            throw new \InvalidArgumentException('Invalid workspace-scoped OAuth intent.');
        }
        return $this->beginTransaction(
            $provider,
            true,
            $intent,
            $linkUser,
            $workspaceId,
            $expectedTenantId,
        );
    }

    public function beginWorkspaceMicrosoftSetup(
        string $provider,
        Id $workspaceId,
        UserEntity $owner,
    ): OAuthTransaction {
        return $this->beginTransaction(
            $provider,
            true,
            OAuthTransaction::INTENT_WORKSPACE_MICROSOFT_SETUP,
            $owner,
            $workspaceId,
        );
    }

    private function beginTransaction(
        string $provider,
        bool $withNonce,
        string $intent,
        ?UserEntity $linkUser = null,
        ?Id $expectedWorkspaceId = null,
        ?MicrosoftTenantId $expectedTenantId = null,
        ?string $context = null,
    ): OAuthTransaction {
        $state = $this->randomToken(32);
        $codeVerifier = $this->randomToken(64);
        $browserBinding = $this->randomToken(32);
        $nonce = $withNonce ? $this->randomToken(32) : null;
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $expiresAt = $now->modify(sprintf('+%d seconds', $this->ttlSeconds));
        $transaction = new OAuthTransaction(
            $state,
            $provider,
            $codeVerifier,
            $this->base64Url(hash('sha256', $codeVerifier, true)),
            $nonce,
            $browserBinding,
            $expiresAt,
            $intent,
            $linkUser?->getId(),
            $expectedWorkspaceId,
            $expectedTenantId,
            $context,
        );

        $connection = $this->em->getConnection();
        $connection->executeStatement(
            'DELETE FROM oauth_transaction WHERE expires_at < :now',
            ['now' => $now->format('Y-m-d H:i:s')]
        );
        $connection->insert('oauth_transaction', [
            'state_hash' => hash('sha256', $state),
            'provider' => $provider,
            'code_verifier' => $codeVerifier,
            'nonce' => $nonce,
            'browser_binding_hash' => hash('sha256', $browserBinding),
            'intent' => $intent,
            'link_user_id' => $linkUser?->getId()->getValue()->getBytes(),
            'expected_workspace_id' => $expectedWorkspaceId?->getValue()->getBytes(),
            'expected_tenant_id' => $expectedTenantId?->value,
            'created_at' => $now->format('Y-m-d H:i:s'),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
        // Only MCP authorizations carry a context: sign-ins keep working on a
        // database that has not received the column yet.
        ] + ($context === null ? [] : ['context' => $context]));

        return $transaction;
    }

    public function consume(
        string $state,
        string $provider,
        string $browserBinding,
    ): OAuthTransaction {
        if (
            !preg_match('/\A[A-Za-z0-9_-]{40,128}\z/', $state)
            || !preg_match('/\A[A-Za-z0-9_-]{40,128}\z/', $browserBinding)
            || !preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $provider)
        ) {
            throw new InvalidOAuthTransactionException('Invalid OAuth transaction.');
        }

        $connection = $this->em->getConnection();
        $stateHash = hash('sha256', $state);
        $bindingHash = hash('sha256', $browserBinding);

        $transaction = $connection->transactional(function () use (
            $connection,
            $state,
            $stateHash,
            $provider,
            $bindingHash,
            $browserBinding,
        ): OAuthTransaction {
            $row = $connection->fetchAssociative(
                'SELECT * '
                . 'FROM oauth_transaction WHERE state_hash = :state_hash '
                . 'AND provider = :provider AND browser_binding_hash = :binding_hash',
                [
                    'state_hash' => $stateHash,
                    'provider' => $provider,
                    'binding_hash' => $bindingHash,
                ]
            );

            if ($row === false) {
                throw new InvalidOAuthTransactionException('Invalid OAuth transaction.');
            }

            $deleted = $connection->delete('oauth_transaction', [
                'state_hash' => $stateHash,
                'provider' => $provider,
                'browser_binding_hash' => $bindingHash,
            ]);
            if ($deleted !== 1) {
                throw new InvalidOAuthTransactionException('OAuth transaction was already consumed.');
            }

            $expiresAt = new DateTimeImmutable(
                (string) $row['expires_at'],
                new DateTimeZone('UTC')
            );
            $linkUserId = null;
            if ($row['link_user_id'] !== null) {
                $bytes = is_resource($row['link_user_id'])
                    ? stream_get_contents($row['link_user_id'])
                    : $row['link_user_id'];
                if (!is_string($bytes) || strlen($bytes) !== 16) {
                    throw new InvalidOAuthTransactionException('Invalid OAuth link transaction.');
                }
                $linkUserId = new Id(Uuid::fromBytes($bytes)->toString());
            }
            $workspaceId = $this->binaryId($row['expected_workspace_id'] ?? null);
            $tenantId = isset($row['expected_tenant_id']) && is_string($row['expected_tenant_id'])
                ? new MicrosoftTenantId($row['expected_tenant_id'])
                : null;

            $codeVerifier = (string) $row['code_verifier'];

            return new OAuthTransaction(
                $state,
                (string) $row['provider'],
                $codeVerifier,
                $this->base64Url(hash('sha256', $codeVerifier, true)),
                $row['nonce'] !== null ? (string) $row['nonce'] : null,
                $browserBinding,
                $expiresAt,
                (string) $row['intent'],
                $linkUserId,
                $workspaceId,
                $tenantId,
                isset($row['context']) && is_string($row['context']) ? $row['context'] : null,
            );
        });

        if (
            $transaction->expiresAt
            <= new DateTimeImmutable('now', new DateTimeZone('UTC'))
        ) {
            throw new InvalidOAuthTransactionException('OAuth transaction expired.');
        }

        return $transaction;
    }

    private function binaryId(mixed $value): ?Id
    {
        if ($value === null) {
            return null;
        }
        $bytes = is_resource($value) ? stream_get_contents($value) : $value;
        if (!is_string($bytes) || strlen($bytes) !== 16) {
            throw new InvalidOAuthTransactionException('Invalid OAuth workspace binding.');
        }
        return new Id(Uuid::fromBytes($bytes)->toString());
    }

    private function randomToken(int $bytes): string
    {
        return $this->base64Url(random_bytes($bytes));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
