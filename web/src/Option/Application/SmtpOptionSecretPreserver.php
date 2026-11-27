<?php

declare(strict_types=1);

namespace Option\Application;

use InvalidArgumentException;
use Option\Infrastructure\OptionResolver;

final class SmtpOptionSecretPreserver
{
    public function __construct(
        private OptionResolver $optionResolver,
        private OptionSecretPolicy $secretPolicy,
    ) {
    }

    /**
     * @param array<string|int,mixed> $submitted
     * @return array<string|int,mixed>
     */
    public function preserve(array $submitted): array
    {
        $optionMap = $this->optionResolver->getOptionMap();
        $currentOptions = $optionMap['option'] ?? [];
        $currentOptions = is_array($currentOptions) ? $currentOptions : [];
        $submittedSmtp = is_object($submitted['smtp'] ?? null)
            ? (array) $submitted['smtp']
            : ($submitted['smtp'] ?? null);
        $currentSmtp = is_object($currentOptions['smtp'] ?? null)
            ? (array) $currentOptions['smtp']
            : ($currentOptions['smtp'] ?? null);

        if (
            is_array($submittedSmtp)
            && $this->secretPolicy->isSentinel(
                $submittedSmtp['password'] ?? null,
            )
            && !$this->sameCredentialBoundary($submittedSmtp, $currentSmtp)
        ) {
            throw new InvalidArgumentException(
                'The configured SMTP password cannot be reused for a different endpoint or username.'
            );
        }

        return $this->secretPolicy->preserveSubmittedSecrets(
            $submitted,
            $currentOptions,
        );
    }

    /**
     * @param array<string|int,mixed> $submitted
     * @param mixed $current
     */
    private function sameCredentialBoundary(
        array $submitted,
        mixed $current,
    ): bool {
        if (!is_array($current)) {
            return false;
        }

        return hash_equals(
            strtolower(trim((string) ($current['host'] ?? ''))),
            strtolower(trim((string) ($submitted['host'] ?? ''))),
        )
            && (int) ($current['port'] ?? 0)
                === (int) ($submitted['port'] ?? 0)
            && hash_equals(
                trim((string) ($current['username'] ?? '')),
                trim((string) ($submitted['username'] ?? '')),
            );
    }
}
