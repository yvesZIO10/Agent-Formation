<?php

declare(strict_types=1);

namespace Agent\Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Shared\Domain\ValueObjects\Id;
use Shared\Domain\WorkspaceScoped;
use User\Domain\Entities\UserEntity;
use Workspace\Domain\Entities\WorkspaceEntity;
use Workspace\Domain\ValueObjects\Name;

/**
 * What a person types on the machine they pair: the machine becomes theirs. The hash is stored, the
 * code shows once. {@see \Agent\Application\WorkstationPairing} spends it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'workstation_pairing_code')]
class PairingCodeEntity implements WorkspaceScoped
{
    public const VALIDITY_SECONDS = 600;

    /** No 0/O, 1/I/L, U: read on a screen and typed by hand. 30^8, about 39 bits. */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const LENGTH = 8;

    #[ORM\Embedded(class: Id::class, columnPrefix: false)]
    private Id $id;

    #[ORM\ManyToOne(targetEntity: WorkspaceEntity::class)]
    #[ORM\JoinColumn(name: 'workspace_id', nullable: false, onDelete: 'CASCADE')]
    private WorkspaceEntity $workspace;

    /** The name the workstation will get. */
    #[ORM\Embedded(class: Name::class, columnPrefix: false)]
    private Name $name;

    #[ORM\ManyToOne(targetEntity: UserEntity::class)]
    #[ORM\JoinColumn(name: 'user_id', onDelete: 'SET NULL')]
    private ?UserEntity $user;

    #[ORM\Column(name: 'code_hash', type: Types::STRING, length: 64, unique: true)]
    private string $codeHash;

    #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $expiresAt;

    #[ORM\Column(name: 'used_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?DateTimeInterface $usedAt = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private DateTimeInterface $createdAt;

    /** The clear code, for the answer to the admin only. */
    private string $code;

    public function __construct(WorkspaceEntity $workspace, Name $name, ?UserEntity $user = null)
    {
        $this->id = new Id();
        $this->workspace = $workspace;
        $this->name = $name;
        $this->user = $user;
        $this->code = self::generate();
        $this->codeHash = self::hashCode($this->code);
        $this->expiresAt = new DateTimeImmutable('+' . self::VALIDITY_SECONDS . ' seconds');
        $this->createdAt = new DateTimeImmutable();
    }

    /** Dashes, spaces and case do not count: « abcd efgh » is ABCD-EFGH. */
    public static function hashCode(string $code): string
    {
        return hash('sha256', strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $code)));
    }

    private static function generate(): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return substr($code, 0, 4) . '-' . substr($code, 4);
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getId(): Id
    {
        return $this->id;
    }

    public function getWorkspace(): WorkspaceEntity
    {
        return $this->workspace;
    }

    public function getName(): Name
    {
        return $this->name;
    }

    public function getUser(): ?UserEntity
    {
        return $this->user;
    }

    public function getExpiresAt(): DateTimeInterface
    {
        return $this->expiresAt;
    }
}
