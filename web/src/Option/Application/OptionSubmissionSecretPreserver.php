<?php

declare(strict_types=1);

namespace Option\Application;

use Option\Infrastructure\OptionResolver;

final class OptionSubmissionSecretPreserver
{
    public function __construct(
        private OptionResolver $optionResolver,
        private OptionSecretPolicy $secretPolicy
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

        return $this->secretPolicy->preserveSubmittedSecrets(
            $submitted,
            is_array($currentOptions) ? $currentOptions : []
        );
    }
}
