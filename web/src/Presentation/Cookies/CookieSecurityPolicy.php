<?php

declare(strict_types=1);

namespace Presentation\Cookies;

use Application;

/**
 * Decides whether browser cookies carry the Secure attribute.
 *
 * Production is HTTPS-only, so the attribute can never be disabled there.
 * Elsewhere the operator may force it with COOKIE_SECURE; otherwise the
 * "site is secure" option decides.
 */
final class CookieSecurityPolicy
{
    /**
     * The option is read through the container, as the three cookies did
     * before this policy gathered the rule.
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function isSecure(): bool
    {
        if ($this->isProduction()) {
            return true;
        }

        $override = env('COOKIE_SECURE');
        if (is_scalar($override) && trim((string) $override) !== '') {
            return filter_var($override, FILTER_VALIDATE_BOOLEAN);
        }

        return (bool) Application::make('option.site.is_secure', false);
    }

    private function isProduction(): bool
    {
        return strtolower(trim((string) env('ENVIRONMENT', 'install'))) === 'prod';
    }
}
