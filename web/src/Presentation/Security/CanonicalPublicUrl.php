<?php

declare(strict_types=1);

namespace Presentation\Security;

use Easy\Container\Attributes\Inject;
use InvalidArgumentException;

/**
 * Builds externally shared links from configured origin data, never Host or
 * forwarding headers supplied by the current request.
 */
final class CanonicalPublicUrl
{
    private string $origin;

    public function __construct(
        #[Inject('option.site.domain')]
        ?string $domain = null,
        #[Inject('option.site.is_secure')]
        ?bool $isSecure = null,
    ) {
        // The back office first, then the environment: a fresh stack has to
        // send links that open, before anyone has reached the settings.
        $domain = $domain ?: (string) env('SITE_DOMAIN', 'localhost');
        $isLocal = in_array(
            strtolower((string) parse_url('http://' . $domain, PHP_URL_HOST)),
            ['127.0.0.1', 'localhost'],
            true,
        );
        $isSecure ??= !$isLocal;

        if (
            strtolower((string) env('ENVIRONMENT', 'prod')) === 'prod'
            && !$isSecure
            && !$isLocal
        ) {
            throw new InvalidArgumentException(
                'The canonical production origin must use HTTPS.'
            );
        }

        $this->origin = $this->resolveOrigin($domain, $isSecure);
    }

    public function forPath(string $path, ?string $fragment = null): string
    {
        if (
            $path === ''
            || !str_starts_with($path, '/')
            || str_starts_with($path, '//')
            || str_contains($path, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            throw new InvalidArgumentException('Canonical URL path is invalid.');
        }

        $parts = parse_url($path);
        if (
            $parts === false
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('Canonical URL path is invalid.');
        }

        if ($fragment === null || $fragment === '') {
            return $this->origin . $path;
        }
        if (
            strlen($fragment) > 4096
            || str_contains($fragment, '#')
            || preg_match('/[\x00-\x1F\x7F]/', $fragment) === 1
        ) {
            throw new InvalidArgumentException(
                'Canonical URL fragment is invalid.'
            );
        }

        return $this->origin . $path . '#' . $fragment;
    }

    private function resolveOrigin(string $domain, bool $isSecure): string
    {
        $scheme = $isSecure ? 'https' : 'http';
        $domain = trim($domain);
        if (
            $domain === ''
            || preg_match('/[@\/?#\\\\\x00-\x1F\x7F]/', $domain) === 1
        ) {
            throw new InvalidArgumentException(
                'Configured canonical domain is invalid.'
            );
        }

        $parts = parse_url($scheme . '://' . $domain);
        if (
            $parts === false
            || !isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (($parts['path'] ?? '') !== '')
        ) {
            throw new InvalidArgumentException(
                'Configured canonical domain is invalid.'
            );
        }

        $host = strtolower((string) $parts['host']);
        if (
            $host !== 'localhost'
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && filter_var(
                $host,
                FILTER_VALIDATE_DOMAIN,
                FILTER_FLAG_HOSTNAME
            ) === false
        ) {
            throw new InvalidArgumentException(
                'Configured canonical domain is invalid.'
            );
        }

        $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
        if (isset($parts['port'])) {
            $authority .= ':' . (int) $parts['port'];
        }

        return $scheme . '://' . $authority;
    }
}
