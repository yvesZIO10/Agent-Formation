<?php

declare(strict_types=1);

namespace Workspace\Domain\ValueObjects;

use InvalidArgumentException;
use SensitiveParameter;

final class ApiKeyChange
{
    private function __construct(
        private string $action,
        private ?string $secret = null,
    ) {
    }

    public static function replace(#[SensitiveParameter] string $secret): self
    {
        $secret = trim($secret);
        if ($secret === '') {
            throw new InvalidArgumentException('A replacement key is required.');
        }

        return new self('replace', $secret);
    }

    public static function delete(): self
    {
        return new self('delete');
    }

    public function isDelete(): bool
    {
        return $this->action === 'delete';
    }

    public function secret(): string
    {
        if ($this->secret === null) {
            throw new InvalidArgumentException('No replacement key is available.');
        }

        return $this->secret;
    }

    /** @return array{action:string,secret:string} */
    public function __debugInfo(): array
    {
        return [
            'action' => $this->action,
            'secret' => '[REDACTED]',
        ];
    }
}
