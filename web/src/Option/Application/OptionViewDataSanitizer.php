<?php

declare(strict_types=1);

namespace Option\Application;

final class OptionViewDataSanitizer
{
    private const ACTIVE_UPLOAD_PATH_PATTERN =
        '~^[\\\\/]uploads[\\\\/][^?#]+\.(?:'
        . 'php(?:[0-9]+)?|phps|phtml|phar|cgi|pl|py|sh|shtml|html?|xhtml|'
        . 'svgz?|xml|js|mjs|cjs)(?:[?#].*)?$~i';

    public function __construct(
        private OptionSecretPolicy $secretPolicy
    ) {
    }

    /**
     * Derives the only browser-safe Intercom credential before redacting the
     * option map. The returned map never contains the source secret.
     *
     * @param array<string|int,mixed> $optionMap
     * @return array{
     *     option_map: array<string|int,mixed>,
     *     intercom_user_hash: null|string
     * }
     */
    public function sanitize(
        array $optionMap,
        ?string $intercomUserId = null
    ): array {
        $intercomUserHash = $this->createIntercomUserHash(
            $optionMap,
            $intercomUserId
        );

        return [
            'option_map' => $this->secretPolicy->mask(
                $this->sanitizeBrowserMedia($optionMap)
            ),
            'intercom_user_hash' => $intercomUserHash,
        ];
    }

    /**
     * Uploads are served from the application origin. Active document formats
     * are blocked by the web server and must never be handed back to browser
     * media components, including when a legacy option still references one.
     *
     * @param array<string|int,mixed> $value
     * @return array<string|int,mixed>
     */
    private function sanitizeBrowserMedia(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sanitizeBrowserMedia($item);
                continue;
            }

            if (
                is_string($item)
                && preg_match(
                    self::ACTIVE_UPLOAD_PATH_PATTERN,
                    $item
                ) === 1
            ) {
                $value[$key] = null;
            }
        }

        return $value;
    }

    /** @param array<string|int,mixed> $optionMap */
    private function createIntercomUserHash(
        array $optionMap,
        ?string $userId
    ): ?string {
        if ($userId === null || $userId === '') {
            return null;
        }

        $option = $optionMap['option'] ?? null;
        $scriptTags = is_array($option) ? ($option['script_tags'] ?? null) : null;
        $intercom = is_array($scriptTags) ? ($scriptTags['intercom'] ?? null) : null;

        if (!is_array($intercom)) {
            return null;
        }

        $secret = $intercom['secret_key'] ?? null;
        if (
            !$this->isEnabled($intercom['is_enabled'] ?? false)
            || !$this->isEnabled($intercom['verification_is_enabled'] ?? false)
            || !is_string($secret)
            || $secret === ''
        ) {
            return null;
        }

        return hash_hmac('sha256', $userId, $secret);
    }

    private function isEnabled(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
