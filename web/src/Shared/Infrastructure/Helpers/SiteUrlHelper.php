<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Helpers;

use Easy\Container\Attributes\Inject;
use RuntimeException;

/**
 * Builds absolute site URLs from the configured site domain.
 *
 * Always uses option.site.domain / option.site.is_secure so forged Host /
 * X-Forwarded-* headers cannot poison outbound emails. Requires site.domain
 * to be set in admin settings.
 */
final class SiteUrlHelper
{
    public function __construct(
        #[Inject('option.site.domain')]
        private ?string $domain = null,
        #[Inject('option.site.is_secure')]
        private mixed $isSecure = null,
    ) {
    }

    /**
     * @throws RuntimeException When option.site.domain is not configured
     */
    public function generate(string $path): string
    {
        $domain = is_string($this->domain) ? trim($this->domain) : '';

        if ($domain === '') {
            throw new RuntimeException(
                'Site domain is not configured. Set it under Admin → Settings → General.'
            );
        }

        $scheme = $this->isSecure ? 'https' : 'http';
        $path = '/' . ltrim($path, '/');

        return $scheme . '://' . $domain . $path;
    }
}
