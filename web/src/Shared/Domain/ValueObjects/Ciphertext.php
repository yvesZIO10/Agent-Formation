<?php

declare(strict_types=1);

namespace Shared\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

/**
 * A secret as stored: the envelope produced by
 * Shared\Infrastructure\Crypto\EncrypterInterface, or nothing.
 *
 * Its constructor accepts only the envelope's shape, so a plaintext token
 * handed to an encrypted column by mistake is refused instead of being
 * written to the database in the clear.
 *
 * One embeddable for every encrypted column, embedded with a prefix -- as
 * ApiKey is -- so a column named "encrypted" under the prefix "credential_"
 * becomes credential_encrypted.
 */
#[ORM\Embeddable]
class Ciphertext implements JsonSerializable
{
    /** v{n}.{iv}.{tag}.{ciphertext}, base64url, the last part may be empty. */
    private const ENVELOPE = '/^v[0-9]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*$/';

    #[ORM\Column(type: Types::TEXT, name: 'encrypted', nullable: true)]
    public readonly ?string $value;

    /**
     * @throws InvalidValueException
     */
    public function __construct(?string $value = null)
    {
        if ($value !== null && !preg_match(self::ENVELOPE, $value)) {
            throw new InvalidValueException(
                'Refusing to store a value that is not encrypted.'
            );
        }

        $this->value = $value;
    }

    public function isEmpty(): bool
    {
        return $this->value === null;
    }

    /**
     * Never the ciphertext: nothing downstream of serialisation -- an API
     * response, a log line -- has any use for it.
     */
    #[Override]
    public function jsonSerialize(): bool
    {
        return $this->value !== null;
    }
}
