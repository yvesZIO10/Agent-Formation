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
     * The client as seen by the last trusted proxy: the right-most
     * X-Forwarded-For hop that is not itself a trusted proxy. Hops to its left,
     * and every other forwarding header (Forwarded, Client-Ip...), come from
     * the client and are never believed: the proxy (Caddy) rewrites only
     * X-Forwarded-For.
     */
    private function getProxiedIp(ServerRequestInterface $request): ?string
    {
        $hops = array_map('trim', explode(',', $request->getHeaderLine('X-Forwarded-For')));

        foreach (array_reverse($hops) as $hop) {
            if (!$this->isInProxiedIps($hop)) {
                return self::isValid($hop) ? $hop : null;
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
     * Check that a given string is a valid IP address.
     */
    private static function isValid(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) !== false;
    }
}
