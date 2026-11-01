<?php

declare(strict_types=1);

namespace Presentation\Security;

use InvalidArgumentException;

final class ModelRegistryServerUrlPolicy
{
    private const ALLOWED_SCHEMES = [
        'http',
        'https',
    ];

    public function validate(mixed $server): string
    {
        $server = $this->requireString($server);
        $this->assertNoControlCharacters($server);
        $this->assertCanonicalWhitespace($server);
        $this->assertNoBackslashes($server);

        $parts = $this->parse($server);
        $this->assertAllowedScheme($parts);
        $this->assertHost($parts);
        $this->assertNoCredentials($parts);
        $this->assertNoQueryOrFragment($parts);
        $this->assertValidUrl($server);

        return $server;
    }

    public function sameOrigin(string $submitted, mixed $current): bool
    {
        if (!is_string($current)) {
            return false;
        }

        try {
            $current = $this->validate($current);
        } catch (InvalidArgumentException) {
            return false;
        }

        return hash_equals(
            $this->origin($current),
            $this->origin($submitted),
        );
    }

    public function sanitizeForView(mixed $server): string
    {
        try {
            return $this->validate($server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    public function isSecure(string $server): bool
    {
        $parts = $this->parse($server);

        return strtolower((string) ($parts['scheme'] ?? '')) === 'https';
    }

    private function requireString(mixed $server): string
    {
        if (!is_string($server) || $server === '') {
            throw $this->invalidUrl();
        }

        return $server;
    }

    private function assertNoControlCharacters(string $server): void
    {
        $rawControl = preg_match('/[\x00-\x1F\x7F]/', $server) === 1;
        $encodedControl = preg_match(
            '/%(?:0[0-9a-f]|1[0-9a-f]|7f)/i',
            $server,
        ) === 1;
        if ($rawControl || $encodedControl) {
            throw new InvalidArgumentException(
                'Model registry server URL contains control characters.',
            );
        }
    }

    private function assertCanonicalWhitespace(string $server): void
    {
        if ($server !== trim($server)) {
            throw $this->invalidUrl();
        }
    }

    private function assertNoBackslashes(string $server): void
    {
        if (str_contains($server, '\\')) {
            throw $this->invalidUrl();
        }
    }

    /** @return array<string,mixed> */
    private function parse(string $server): array
    {
        $parts = parse_url($server);
        if (!is_array($parts)) {
            throw $this->invalidUrl();
        }

        return $parts;
    }

    /** @param array<string,mixed> $parts */
    private function assertAllowedScheme(array $parts): void
    {
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, self::ALLOWED_SCHEMES, true)) {
            throw new InvalidArgumentException(
                'Model registry server URL scheme is not allowed.',
            );
        }
    }

    /** @param array<string,mixed> $parts */
    private function assertHost(array $parts): void
    {
        if (!is_string($parts['host'] ?? null) || $parts['host'] === '') {
            throw new InvalidArgumentException(
                'Model registry server URL must contain a host.',
            );
        }
    }

    /** @param array<string,mixed> $parts */
    private function assertNoCredentials(array $parts): void
    {
        if (array_key_exists('user', $parts) || array_key_exists('pass', $parts)) {
            throw new InvalidArgumentException(
                'Model registry server URL must not contain embedded credentials.',
            );
        }
    }

    /** @param array<string,mixed> $parts */
    private function assertNoQueryOrFragment(array $parts): void
    {
        if (array_key_exists('query', $parts) || array_key_exists('fragment', $parts)) {
            throw new InvalidArgumentException(
                'Model registry server URL must not contain a query or fragment.',
            );
        }
    }

    private function assertValidUrl(string $server): void
    {
        if (filter_var($server, FILTER_VALIDATE_URL) === false) {
            throw $this->invalidUrl();
        }
    }

    private function origin(string $server): string
    {
        $parts = $this->parse($server);
        $scheme = strtolower((string) $parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme
            . '://'
            . strtolower((string) $parts['host'])
            . ':'
            . $port;
    }

    private function invalidUrl(): InvalidArgumentException
    {
        return new InvalidArgumentException(
            'Invalid model registry server URL.',
        );
    }
}
