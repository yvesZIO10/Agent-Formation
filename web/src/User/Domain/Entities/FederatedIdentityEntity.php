<?php

declare(strict_types=1);

namespace User\Domain\Entities;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'federated_identity')]
#[ORM\UniqueConstraint(name: 'federated_identity_user_provider_uniq', columns: ['user_id', 'provider'])]
final class FederatedIdentityEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 32)]
    private string $provider;

    #[ORM\Id]
    // Provider subjects are opaque, case-sensitive identifiers. The MySQL
    // migration pins this column to utf8mb4_bin; SQLite is case-sensitive by
    // default. Keeping the vendor-specific collation out of ORM metadata lets
    // SchemaTool remain portable for tests and disaster-recovery rehearsals.
    #[ORM\Column(type: Types::STRING, length: 255)]
    private string $subject;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private UserEntity $user;

    #[ORM\Column(name: 'email_at_link', type: Types::STRING, length: 320)]
    private string $emailAtLink;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeImmutable $updatedAt;

    public function __construct(
        string $provider,
        string $subject,
        UserEntity $user,
        string $emailAtLink,
    ) {
        $this->provider = $provider;
        $this->subject = $subject;
        $this->user = $user;
        $this->emailAtLink = $emailAtLink;
        $this->createdAt = new DateTimeImmutable();
        $this->updatedAt = $this->createdAt;
    }

    public function getUser(): UserEntity
    {
        return $this->user;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getEmailAtLink(): string
    {
        return $this->emailAtLink;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touch(string $email): void
    {
        $this->emailAtLink = $email;
        $this->updatedAt = new DateTimeImmutable();
    }
}
