<?php

declare(strict_types=1);

namespace Billing\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

#[ORM\Embeddable]
class TaxAmount implements JsonSerializable
{
    #[ORM\Column(type: Types::INTEGER, name: 'tax', options: ['default' => 0])]
    public readonly int $value;

    public function __construct(int $value = 0)
    {
        $this->ensureValueIsValid($value);
        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): int
    {
        return $this->value;
    }

    private function ensureValueIsValid(int $value): void
    {
        if ($value < 0) {
            throw new InvalidValueException(sprintf(
                '<%s> does not allow the value <%s>. Value must be 0 or greater.',
                static::class,
                $value
            ));
        }
    }
}
