<?php

declare(strict_types=1);

namespace Presentation\Security;

use InvalidArgumentException;
use Option\Application\OptionSecretPolicy;

final class ModelRegistrySubmissionPolicy
{
    private const LEGACY_SENTINELS = [
        'hidden-in-demo',
        'hidden in demo',
    ];

    private ModelRegistryHeaderSubmissionPolicy $headerPolicy;

    public function __construct(
        private ModelRegistryServerUrlPolicy $serverUrlPolicy,
        ?ModelRegistryHeaderSubmissionPolicy $headerPolicy = null,
    ) {
        $this->headerPolicy = $headerPolicy
            ?? new ModelRegistryHeaderSubmissionPolicy();
    }

    /**
     * @param array<string,mixed> $submitted
     * @param null|array<string,mixed> $current
     * @return array<string,mixed>
     */
    public function preserve(array $submitted, ?array $current): array
    {
        if (!array_key_exists('server', $submitted)) {
            throw new InvalidArgumentException(
                'Model registry server URL is required.',
            );
        }

        $submitted['server'] = $this->serverUrlPolicy->validate(
            $submitted['server'],
        );
        $this->assertSecretOrigin($submitted, $current);
        $submitted = $this->preserveApiKey($submitted, $current);
        $submitted = $this->preserveHeaders($submitted, $current);
        $this->assertEncryptedSecretTransport($submitted);

        return $submitted;
    }

    /**
     * @param array<string,mixed> $submitted
     * @param null|array<string,mixed> $current
     */
    private function assertSecretOrigin(
        array $submitted,
        ?array $current,
    ): void {
        if (!$this->containsSentinel($submitted)) {
            return;
        }

        if (
            !$this->serverUrlPolicy->sameOrigin(
                (string) $submitted['server'],
                $current['server'] ?? null,
            )
        ) {
            throw new InvalidArgumentException(
                'Configured secrets cannot be reused for a different model registry origin.',
            );
        }
    }

    /**
     * @param array<string,mixed> $submitted
     * @param null|array<string,mixed> $current
     * @return array<string,mixed>
     */
    private function preserveApiKey(array $submitted, ?array $current): array
    {
        $value = $submitted['api_key'] ?? null;
        if (!array_key_exists('api_key', $submitted) || !$this->isSentinel($value)) {
            return $submitted;
        }

        $submitted['api_key'] = $this->requireCurrentSecret(
            $current['api_key'] ?? null,
            'model_registry.api_key',
        );

        return $submitted;
    }

    /**
     * @param array<string,mixed> $submitted
     * @param null|array<string,mixed> $current
     * @return array<string,mixed>
     */
    private function preserveHeaders(array $submitted, ?array $current): array
    {
        if (!isset($submitted['headers']) || !is_array($submitted['headers'])) {
            return $submitted;
        }

        $currentHeaders = is_array($current['headers'] ?? null)
            ? $current['headers']
            : [];
        $submitted['headers'] = $this->headerPolicy->preserve(
            $submitted['headers'],
            $currentHeaders,
        );

        return $submitted;
    }

    /** @param array<string,mixed> $submission */
    private function assertEncryptedSecretTransport(array $submission): void
    {
        if ($this->serverUrlPolicy->isSecure((string) $submission['server'])) {
            return;
        }
        if (
            $this->hasConfiguredValue($submission['api_key'] ?? null)
            || $this->headerPolicy->containsConfiguredSecret(
                $submission['headers'] ?? [],
            )
        ) {
            throw new InvalidArgumentException(
                'Model registry secrets require HTTPS transport.',
            );
        }
    }

    /** @param array<string,mixed> $submission */
    private function containsSentinel(array $submission): bool
    {
        return $this->isSentinel($submission['api_key'] ?? null)
            || $this->headerPolicy->containsSentinel(
                $submission['headers'] ?? [],
            );
    }

    private function requireCurrentSecret(mixed $value, string $path): string
    {
        if (
            !is_string($value)
            || !$this->hasConfiguredValue($value)
            || $this->isSentinel($value)
        ) {
            throw new InvalidArgumentException(
                "No configured secret exists for {$path}.",
            );
        }

        return $value;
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
}
