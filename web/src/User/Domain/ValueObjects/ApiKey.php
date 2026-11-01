<?php

declare(strict_types=1);

namespace User\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Random\RandomException;

#[ORM\Embeddable]
class ApiKey implements JsonSerializable
{
    #[ORM\Column(type: Types::STRING, name: "api_key_hash", nullable: true, unique: true)]
    public readonly ?string $hash;

    #[ORM\Column(type: Types::STRING, name: "api_key_mask", nullable: true)]
    public readonly ?string $mask;

    private ?string $key = null;

    /**
     * @param null|string $key The key to wrap, or null to generate one.
     * @param bool $revoked Build the absent-key state instead. Prefer the
     *                      revoked() factory; this flag exists because
     *                      readonly properties must be assigned in the
     *                      constructor.
     * @throws RandomException
     */
    public function __construct(?string $key = null, bool $revoked = false)
    {
        if ($revoked) {
            $this->hash = null;
            $this->mask = null;
            $this->key = null;

            return;
        }

        if (!$key) {
            $key = bin2hex(random_bytes(32));
        }

        $this->hash = sha1($key);

        // Mask the key in a way that only the first 4 and last 4 characters are visible
        $this->mask = substr($key, 0, 4) . str_repeat('*', 24) . substr($key, -4);
        $this->key = $key;
    }

    /**
     * An absent key. Used to revoke access without issuing a replacement —
     * both columns are nullable, so this persists as "no key at all" and can
     * never match a lookup.
     */
    public static function revoked(): self
    {
        return new self(revoked: true);
    }

    public function isRevoked(): bool
    {
        return $this->hash === null;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->key ?: $this->mask;
    }
}
