<?php

declare(strict_types=1);

namespace User\Application\Commands;

use Shared\Infrastructure\CommandBus\Attributes\Handler;
use User\Application\CommandHandlers\ProvisionMicrosoftManagedUserCommandHandler;
use User\Domain\ValueObjects\FirstName;
use User\Domain\ValueObjects\LastName;

#[Handler(ProvisionMicrosoftManagedUserCommandHandler::class)]
final class ProvisionMicrosoftManagedUserCommand
{
    public FirstName $firstName;
    public LastName $lastName;

    public function __construct(?string $firstName, ?string $lastName)
    {
        $this->firstName = new FirstName($this->safeName($firstName, 'Microsoft'));
        $this->lastName = new LastName($this->safeName($lastName, 'User'));
    }

    private function safeName(?string $value, string $fallback): string
    {
        $value = trim((string) $value);
        if ($value === '' || !preg_match('/^[\p{L}\p{M}\s\'\-]+$/u', $value)) {
            return $fallback;
        }
        return mb_substr($value, 0, 50);
    }
}
