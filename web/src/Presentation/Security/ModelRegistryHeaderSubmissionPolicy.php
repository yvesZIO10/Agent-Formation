<?php

declare(strict_types=1);

namespace Presentation\Security;

use InvalidArgumentException;
use Option\Application\OptionSecretPolicy;

final class ModelRegistryHeaderSubmissionPolicy
{
    private const LEGACY_SENTINELS = [
        'hidden-in-demo',
        'hidden in demo',
    ];

    /**
     * @param array<int|string,mixed> $submitted
     * @param array<int|string,mixed> $current
     * @return array<int|string,array<string,mixed>>
     */
    public function preserve(array $submitted, array $current): array
    {
        $currentValues = $this->indexCurrentHeaderValues($current);
        $preserved = [];

        foreach ($submitted as $index => $header) {
            $preserved[$index] = $this->preserveHeader(
                $header,
                $index,
                $currentValues,
            );
        }

        return $preserved;
    }

    public function containsSentinel(mixed $headers): bool
    {
        if (!is_array($headers)) {
            return false;
        }

        foreach ($headers as $header) {
            if (is_array($header) && $this->isSentinel($header['value'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    public function containsConfiguredSecret(mixed $headers): bool
    {
        if (!is_array($headers)) {
            return false;
        }

        foreach ($headers as $header) {
            if (
                is_array($header)
                && $this->hasConfiguredValue($header['value'] ?? null)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string,list<string>> $currentValues
     * @return array<string,mixed>
     */
    private function preserveHeader(
        mixed $header,
        int|string $index,
        array &$currentValues,
    ): array {
        if (!is_array($header)) {
            throw new InvalidArgumentException(
                "Invalid model registry header at index {$index}.",
            );
        }

        $name = $this->validateHeaderName($header['key'] ?? null, $index);
        $value = $header['value'] ?? null;
        if (!$this->isSentinel($value)) {
            $this->assertSafeHeaderValue($value, $name);
            return $header;
        }

        $normalizedName = $this->normalizeHeaderName($name);
        $candidates = $currentValues[$normalizedName] ?? [];
        if (count($candidates) !== 1) {
            throw new InvalidArgumentException(
                "No unambiguous configured secret exists for header {$name}.",
            );
        }

        $header['value'] = $candidates[0];
        $this->assertSafeHeaderValue($header['value'], $name);
        unset($currentValues[$normalizedName]);

        return $header;
    }

    private function validateHeaderName(mixed $value, int|string $index): string
    {
        $name = trim((string) $value);
        $valid = $name !== '' && preg_match(
            "/\A[!#$%&'*+.^_`|~0-9A-Za-z-]+\z/D",
            $name,
        ) === 1;
        if (!$valid) {
            throw new InvalidArgumentException(
                "Invalid model registry header name at index {$index}.",
            );
        }

        return $name;
    }

    private function assertSafeHeaderValue(mixed $value, string $name): void
    {
        if (!is_string($value)) {
            throw new InvalidArgumentException(
                "Invalid model registry header value for {$name}.",
            );
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
            throw new InvalidArgumentException(
                "Invalid model registry header value for {$name}.",
            );
        }
    }

    /**
     * @param array<int|string,mixed> $headers
     * @return array<string,list<string>>
     */
    private function indexCurrentHeaderValues(array $headers): array
    {
        $values = [];

        foreach ($headers as $header) {
            if (!is_array($header)) {
                continue;
            }

            $name = (string) ($header['key'] ?? '');
            $value = $header['value'] ?? null;
            if (
                trim($name) === ''
                || !is_string($value)
                || !$this->hasConfiguredValue($value)
                || $this->isSentinel($value)
            ) {
                continue;
            }

            $values[$this->normalizeHeaderName($name)][] = $value;
        }

        return $values;
    }

    private function hasConfiguredValue(mixed $value): bool
    {
        return is_string($value) ? $value !== '' : $value !== null;
    }

    private function isSentinel(mixed $value): bool
    {
        return is_string($value)
            && (
                hash_equals(OptionSecretPolicy::SENTINEL, $value)
                || in_array($value, self::LEGACY_SENTINELS, true)
            );
    }

    private function normalizeHeaderName(string $name): string
    {
        return strtolower(str_replace('_', '-', trim($name)));
    }
}
