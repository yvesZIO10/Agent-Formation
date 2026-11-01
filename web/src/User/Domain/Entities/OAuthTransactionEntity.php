<?php

declare(strict_types=1);

namespace User\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'oauth_transaction')]
#[ORM\Index(columns: ['expires_at'], name: 'oauth_transaction_expires_idx')]
final class OAuthTransactionEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'state_hash', type: Types::STRING, length: 64)]
    private string $stateHash; // @phpstan-ignore property.unused

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $provider; // @phpstan-ignore property.unused

    #[ORM\Column(name: 'code_verifier', type: Types::STRING, length: 128)]
    private string $codeVerifier; // @phpstan-ignore property.unused

    #[ORM\Column(type: Types::STRING, length: 128, nullable: true)]
    private ?string $nonce; // @phpstan-ignore property.unused

    #[ORM\Column(name: 'browser_binding_hash', type: Types::STRING, length: 64)]
    private string $browserBindingHash; // @phpstan-ignore property.unused

    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $intent; // @phpstan-ignore property.unused

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'link_user_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?UserEntity $linkUser; // @phpstan-ignore property.unused

    #[ORM\Column(name: 'expected_workspace_id', type: 'uuid_binary', nullable: true)]
    private mixed $expectedWorkspaceId; // @phpstan-ignore property.unused

    #[ORM\Column(name: 'expected_tenant_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $expectedTenantId; // @phpstan-ignore property.unused

    /** What the transaction is for, e.g. the MCP connection being authorized. */
    #[ORM\Column(name: 'context', type: Types::STRING, length: 64, nullable: true)]
    private ?string $context; // @phpstan-ignore property.unused

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt; // @phpstan-ignore property.unused

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $expiresAt; // @phpstan-ignore property.unused

    private function __construct()
    {
    }
}
