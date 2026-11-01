<?php

declare(strict_types=1);

namespace Presentation\Security;

use Option\Application\OptionSecretPolicy;

final class ModelRegistrySecretPolicy
{
    private ModelRegistryServerUrlPolicy $serverUrlPolicy;
    private ModelRegistrySubmissionPolicy $submissionPolicy;

    public function __construct(
        ?ModelRegistryServerUrlPolicy $serverUrlPolicy = null,
        ?ModelRegistrySubmissionPolicy $submissionPolicy = null,
    ) {
        $this->serverUrlPolicy = $serverUrlPolicy
            ?? new ModelRegistryServerUrlPolicy();
        $this->submissionPolicy = $submissionPolicy
            ?? new ModelRegistrySubmissionPolicy($this->serverUrlPolicy);
    }

    /**
     * @param array<string,mixed> $config
     * @return array<string,mixed>
     */
    public function maskConfig(array $config): array
    {
        $model = $config['model'] ?? null;
        $registry = is_array($model) ? ($model['registry'] ?? null) : null;
        $directory = is_array($registry) ? ($registry['directory'] ?? null) : null;

        if (!is_array($directory)) {
            return $config;
        }

        foreach ($directory as $index => $service) {
            if (is_array($service)) {
                $directory[$index] = $this->maskService($service);
            }
        }

        $config['model']['registry']['directory'] = $directory;

        return $config;
    }

    /**
     * @param array<string,mixed> $service
     * @return array<string,mixed>
     */
    public function maskService(array $service): array
    {
        if (array_key_exists('server', $service)) {
            $service['server'] = $this->serverUrlPolicy->sanitizeForView(
                $service['server'],
            );
        }

        if (
            array_key_exists('api_key', $service)
            && $this->hasConfiguredValue($service['api_key'])
        ) {
            $service['api_key'] = OptionSecretPolicy::SENTINEL;
        }

        $headers = $service['headers'] ?? null;
        if (!is_array($headers)) {
            return $service;
        }

        foreach ($headers as $index => $header) {
            if (
                !is_array($header)
                || !$this->hasConfiguredValue($header['value'] ?? null)
            ) {
                continue;
            }

            $headers[$index]['value'] = OptionSecretPolicy::SENTINEL;
        }

        $service['headers'] = $headers;

        return $service;
    }

    /**
     * @param array<string,mixed> $submitted
     * @param null|array<string,mixed> $current
     * @return array<string,mixed>
     */
    public function preserveSubmission(
        array $submitted,
        ?array $current,
    ): array {
        return $this->submissionPolicy->preserve($submitted, $current);
    }

    public function validateServerUrl(mixed $server): string
    {
        return $this->serverUrlPolicy->validate($server);
    }

    private function hasConfiguredValue(mixed $value): bool
    {
        return is_string($value) ? $value !== '' : $value !== null;
    }
}
