<?php

declare(strict_types=1);

namespace Presentation\Security;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Validates browser-origin evidence without trusting forwarded host headers.
 */
final class SameOriginPolicy
{
    /** @var list<string> */
    private const SUPPORTED_SCHEMES = ['http', 'https'];

    public function allows(ServerRequestInterface $request): bool
    {
        $origin = trim($request->getHeaderLine('Origin'));
        if ($origin === '') {
            return strtolower($request->getHeaderLine('Sec-Fetch-Site'))
                === 'same-origin';
        }

        $originAuthority = $this->normalizeOrigin($origin);
        $requestAuthority = $this->normalizeRequestAuthority($request);

        return $originAuthority !== null
            && $requestAuthority !== null
            && hash_equals($requestAuthority, $originAuthority);
    }

    private function normalizeOrigin(string $origin): ?string
    {
        $parts = parse_url($origin);
        if (!$this->hasValidOriginShape($parts)) {
            return null;
        }

        return $this->normalizeAuthority(
            (string) $parts['scheme'],
            (string) $parts['host'],
            isset($parts['port']) ? (int) $parts['port'] : null,
        );
    }

    private function normalizeRequestAuthority(
        ServerRequestInterface $request,
    ): ?string {
        $uri = $request->getUri();

        return $this->normalizeAuthority(
            $uri->getScheme(),
            $uri->getHost(),
            $uri->getPort(),
        );
    }

    /** @param array<string,mixed>|false $parts */
    private function hasValidOriginShape(array|false $parts): bool
    {
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }

        return !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment'])
            && ($parts['path'] ?? '') === '';
    }

    private function normalizeAuthority(
        string $scheme,
        string $host,
        ?int $port,
    ): ?string {
        $scheme = strtolower($scheme);
        $host = strtolower($host);
        if (!in_array($scheme, self::SUPPORTED_SCHEMES, true) || $host === '') {
            return null;
        }

        $port ??= $scheme === 'https' ? 443 : 80;

        return $scheme . '://' . $host . ':' . $port;
    }
}
