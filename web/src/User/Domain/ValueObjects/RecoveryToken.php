<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;

#[ORM\Embeddable]
class RecoveryToken implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: "recovery_token", nullable: true)]
    public readonly ?string $value;

    public function __construct(?string $value = null)
    {
        $this->value =  $value;
    }

    public static function digest(self $plaintext): self
    {
        return new self(
            $plaintext->value === null
                ? null
                : hash('sha256', $plaintext->value)
        );
    }

    public function matches(self $plaintext): bool
    {
        if ($this->value === null || $plaintext->value === null) {
            return false;
        }

        return hash_equals(
            $this->value,
            hash('sha256', $plaintext->value)
        );
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }
}
