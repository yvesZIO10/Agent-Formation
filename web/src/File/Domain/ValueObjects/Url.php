<?php

declare(strict_types=1);

namespace File\Domain\ValueObjects;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use JsonSerializable;
use Override;
use Shared\Domain\Exceptions\InvalidValueException;

#[ORM\Embeddable]
class Url implements JsonSerializable
{
    #[ORM\Column(type: Types::TEXT, name: "url", nullable: true)]
    public readonly ?string $value;

    public function __construct(?string $value = null)
    {
        $this->ensureValueIsValid($value);
        $this->value = $value;
    }

    #[Override]
    public function jsonSerialize(): ?string
    {
        return $this->value;
    }

    private function ensureValueIsValid(?string $value): void
    {
        if (
            is_null($value)
            || filter_var($value, FILTER_VALIDATE_URL)
            || $this->isSafeRootRelativeUrl($value)
        ) {
            return;
        }

        throw new InvalidValueException(sprintf(
            '<%s> does not allow the value <%s>.',
            static::class,
            $value
        ));
    }

    private function isSafeRootRelativeUrl(string $value): bool
    {
        return str_starts_with($value, '/')
            && !str_starts_with($value, '//')
            && !str_contains($value, '\\')
            && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1;
    }
}
