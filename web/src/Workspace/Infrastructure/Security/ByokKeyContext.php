<?php

declare(strict_types=1);

namespace Workspace\Infrastructure\Security;

use SensitiveParameter;
use Workspace\Domain\ValueObjects\ByokProvider;

/** Request-scoped plaintext holder cleared by ByokMiddleware in a finally. */
final class ByokKeyContext
{
    /** @var array<string,string> */
    private array $keys = [];

    public function set(
        ByokProvider $provider,
        #[SensitiveParameter] ?string $secret,
    ): void {
        $this->clearProvider($provider);
        if ($secret !== null && $secret !== '') {
            $this->keys[$provider->value] = $secret;
        }
    }

    public function get(ByokProvider $provider): ?string
    {
        return $this->keys[$provider->value] ?? null;
    }

    public function clear(): void
    {
        foreach (ByokProvider::cases() as $provider) {
            $this->clearProvider($provider);
        }
    }

    /** @return array{openai:string,anthropic:string} */
    public function __debugInfo(): array
    {
        return [
            'openai' => isset($this->keys[ByokProvider::OpenAI->value])
                ? '[REDACTED]' : '[UNSET]',
            'anthropic' => isset($this->keys[ByokProvider::Anthropic->value])
                ? '[REDACTED]' : '[UNSET]',
        ];
    }

    private function clearProvider(ByokProvider $provider): void
    {
        if (isset($this->keys[$provider->value])) {
            sodium_memzero($this->keys[$provider->value]);
            unset($this->keys[$provider->value]);
        }
    }
}
