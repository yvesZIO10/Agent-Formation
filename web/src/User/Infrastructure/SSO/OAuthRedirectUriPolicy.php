<?php

declare(strict_types=1);

namespace User\Infrastructure\SSO;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;

final class OAuthRedirectUriPolicy
{
    public function __construct(
        #[Inject('option.site.domain')]
        private string $domain = 'localhost',
        #[Inject('option.site.is_secure')]
        private bool $isSecure = true,
    ) {
    }

    public function forProvider(string $provider): string
    {
        if (!preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $provider)) {
            throw new InvalidArgumentException('Invalid OAuth provider identifier.');
        }

        return $this->forPath('/auth/' . $provider);
    }

    /**
     * The same validated origin, for a return path that is not an SSO one.
     *
     * Composio's consent page also has to send the person back here, and
     * building that address from the incoming request would let a forged Host
     * header choose where the return lands. The host comes from the settings,
     * exactly as it does for a login provider.
     */
    public function forPath(string $path): string
    {
        if (!str_starts_with($path, '/') || preg_match('/[\\\\\x00-\x1F\x7F]/', $path)) {
            throw new InvalidArgumentException('Invalid OAuth return path.');
        }

        if (
            strtolower(trim((string) env('ENVIRONMENT', 'install'))) === 'prod'
            && !$this->isSecure
        ) {
            throw new InvalidArgumentException(
                'OAuth redirect URIs require HTTPS in production.'
            );
        }

        $scheme = $this->isSecure ? 'https' : 'http';
        if (preg_match('/[@\/?#\\\\\x00-\x1F\x7F]/', $this->domain)) {
            throw new InvalidArgumentException('Configured OAuth redirect host is invalid.');
        }
        $parts = parse_url($scheme . '://' . $this->domain);
        if (
            $parts === false
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (($parts['path'] ?? '') !== '')
        ) {
            throw new InvalidArgumentException('Configured OAuth redirect host is invalid.');
        }

        $host = strtolower((string) $parts['host']);
        if (
            $host !== 'localhost'
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
        ) {
            throw new InvalidArgumentException('Configured OAuth redirect host is invalid.');
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
        if ($port !== null) {
            $authority .= ':' . $port;
        }

        return sprintf('%s://%s%s', $scheme, $authority, $path);
    }
}
