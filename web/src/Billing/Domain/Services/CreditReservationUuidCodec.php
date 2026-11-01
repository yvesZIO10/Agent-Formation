<?php

declare(strict_types=1);

namespace Billing\Domain\Services;

use Ramsey\Uuid\UuidFactory;

/**
 * Keeps UUID generation and binary database encoding behind an instance API.
 */
final class CreditReservationUuidCodec
{
    private UuidFactory $factory;

    public function __construct(?UuidFactory $factory = null)
    {
        $this->factory = $factory ?? new UuidFactory();
    }

    public function create(): CreditReservationIdentifier
    {
        $uuid = $this->factory->uuid7();

        return new CreditReservationIdentifier(
            $uuid->toString(),
            $uuid->getBytes(),
        );
    }

    public function bytes(string $uuid): string
    {
        return $this->factory->fromString($uuid)->getBytes();
    }

    public function fromBytes(mixed $rowId): string
    {
        return $this->factory
            ->fromBytes($this->rowBytes($rowId))
            ->toString();
    }

    public function rowBytes(mixed $rowId): string
    {
        if (is_resource($rowId)) {
            return (string) stream_get_contents($rowId);
        }

        return (string) $rowId;
    }
}
