<?php

declare(strict_types=1);

namespace Presentation\Middlewares;

use InvalidArgumentException;
use Presentation\Security\TrustedProxies;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ClientIpMiddleware implements MiddlewareInterface
{
    /**
     * Only trust X-Forwarded-For (set by nginx) first so external clients cannot spoof
     * unstripped Forwarded / Forwarded-For / Client-Ip headers ahead of the proxy chain.
     *
     * @var string[] The trusted proxy headers
     */
    private array $proxyHeaders = [
        'X-Forwarded-For',
        'Forwarded',
    ];

    private TrustedProxies $proxies;

    /**
     * @param null|string[] $trustedProxyIps Exact IPs or IPv4/IPv6 CIDRs;
     *        null reads TRUSTED_PROXY_IPS.
     * @throws InvalidArgumentException when an entry is not an IP or a CIDR
     */
    public function __construct(?array $trustedProxyIps = null)
    {
        $this->proxies = new TrustedProxies($trustedProxyIps);
    }

    /**
     * Process a server request and return a response.
     */
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler
    ): ResponseInterface {
        $ip = $this->getIp($request);
        $request = $request->withAttribute(self::class, $ip);

        return $handler->handle($request);
    }

    /**
     * Detect and return the ip.
     */
    private function getIp(ServerRequestInterface $request): ?string
    {
        $localIp = $this->getLocalIp($request);

        // Forwarding headers are attacker-controlled unless the direct peer is
        // an explicitly trusted reverse proxy. With no allowlist configured,
        // always use REMOTE_ADDR.
        if ($localIp === null || !$this->isInProxiedIps($localIp)) {
            return $localIp;
        }

        $proxiedIp = $this->getProxiedIp($request);

        if (!empty($proxiedIp)) {
            // Found IP address via proxy-defined headers.
            return $proxiedIp;
        }

        return $localIp;
    }

    /**
     * Checks if the given ip address is one of the trusted proxies.
     */
    private function isInProxiedIps(string $ip): bool
    {
        return $this->proxies->trusts($ip);
    }

    /**
     * Returns the first valid proxied IP found.
     */
    private function getProxiedIp(ServerRequestInterface $request): ?string
    {
        foreach ($this->proxyHeaders as $name) {
            if ($request->hasHeader($name)) {
                if (substr($name, -9) === 'Forwarded') {
                    $ip = $this->getForwardedHeaderIp($request->getHeaderLine($name));
                } else {
                    $ip = $this->getHeaderIp($request->getHeaderLine($name));
                }

                if ($ip !== null) {
                    return $ip;
                }
            }
        }

        return null;
    }

    /**
     * Returns the remote address of the request, if valid.
     */
    private function getLocalIp(ServerRequestInterface $request): ?string
    {
        $server = $request->getServerParams();
        $ip = trim($server['REMOTE_ADDR'] ?? '', '[]');

        return self::isValid($ip) ? $ip : null;
    }

    /**
     * Returns the first valid ip found in the Forwarded or X-Forwarded header.
     */
    private function getForwardedHeaderIp(string $header): ?string
    {
        foreach (array_reverse(array_map('trim', explode(',', strtolower($header)))) as $values) {
            foreach (array_reverse(array_map('trim', explode(';', $values))) as $directive) {
                if (strpos($directive, 'for=') !== 0) {
                    continue;
                }

                $ip = trim(substr($directive, 4));

                if (self::isValid($ip) && !$this->isInProxiedIps($ip)) {
                    return $ip;
                }
            }
        }

        return null;
    }

    /**
     * Returns the first valid ip found in the header.
     */
    private function getHeaderIp(string $header): ?string
    {
        foreach (array_reverse(array_map('trim', explode(',', $header))) as $ip) {
            if (self::isValid($ip) && !$this->isInProxiedIps($ip)) {
                return $ip;
            }
        }

        return null;
    }

    /**
     * Check that a given string is a valid IP address.
     */
    private static function isValid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) !== false;
    }
}
