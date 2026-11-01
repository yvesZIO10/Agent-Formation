<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Http;

use Psr\Http\Message\UriInterface;
use Shared\Infrastructure\Http\Exceptions\BlockedAddressException;

/**
 * Decides whether a URL supplied by a user may be fetched by the server.
 *
 * The threat is server-side request forgery: a user asks the application to
 * fetch a URL, and the URL points somewhere only the server can reach -- the
 * cloud metadata endpoint at 169.254.169.254, a database on the private
 * network, an admin panel on localhost. This guard is applied to destinations
 * someone other than the administrator chose. Endpoints the administrator
 * configured, such as a local Ollama server, go through the ordinary client
 * and are deliberately not subject to it.
 *
 * It resolves the name itself and checks every address the name resolves
 * to, and the caller then connects to the address it returned -- never to
 * the name again. Checking a name and letting the transport resolve it a
 * second time would leave a window for DNS rebinding: a record with a short
 * TTL that answers the check with a public address and the connection with a
 * private one.
 *
 * Behind an outbound proxy, the proxy resolves names itself and pinning has
 * no effect; the checks here still run, but the proxy is then part of the
 * boundary.
 *
 * Avatawork (k10): the one rule set for user-supplied addresses. Web reading
 * and Veille (WebResearchUrlGuard) ask isPublicAddress() / isReservedHost()
 * rather than keeping their own lists, so the two can no longer drift.
 */
final class AddressGuard
{
    /**
     * IPv4 ranges that are never a legitimate public destination.
     *
     * @var list<string>
     */
    private const IPV4_DENIED = [
        '0.0.0.0/8',        // "this" network
        '10.0.0.0/8',       // private
        '100.64.0.0/10',    // carrier-grade NAT
        '127.0.0.0/8',      // loopback
        '169.254.0.0/16',   // link-local, including cloud metadata
        '172.16.0.0/12',    // private
        '192.0.0.0/24',     // IETF protocol assignments
        '192.0.2.0/24',     // documentation
        '192.31.196.0/24',  // AS112
        '192.52.193.0/24',  // AMT
        '192.88.99.0/24',   // deprecated 6to4 relay
        '192.168.0.0/16',   // private
        '192.175.48.0/24',  // AS112
        '198.18.0.0/15',    // benchmarking
        '198.51.100.0/24',  // documentation
        '203.0.113.0/24',   // documentation
        '224.0.0.0/4',      // multicast
        '240.0.0.0/4',      // reserved, including broadcast
    ];

    /**
     * IPv6 ranges that are never a legitimate public destination.
     *
     * Transition prefixes (6to4, Teredo, local-use NAT64) are refused
     * outright rather than decoded. The well-known NAT64 prefix is the
     * exception, judged by the IPv4 it carries (isPublic): DNS64 resolvers
     * answer every IPv4-only host with one, and they are ordinary on
     * corporate networks. Outside 2000::/3 nothing is public either.
     *
     * @var list<string>
     */
    private const IPV6_DENIED = [
        '::/128',           // unspecified
        '::1/128',          // loopback
        '::/96',            // IPv4-compatible (deprecated)
        '::ffff:0:0:0/96',  // IPv4-translated
        '64:ff9b:1::/48',   // local-use NAT64
        '100::/64',         // discard
        '2001::/32',        // Teredo
        '2001:2::/48',      // benchmarking
        '2001:10::/28',     // ORCHIDv1
        '2001:20::/28',     // ORCHIDv2
        '2001:db8::/32',    // documentation
        '2002::/16',        // 6to4
        'fc00::/7',         // unique local
        'fe80::/10',        // link-local
        'fec0::/10',        // site-local (deprecated)
        'ff00::/8',         // multicast
    ];

    /** Names that are internal by definition. */
    private const DENIED_NAMES = [
        'localhost',
        'metadata',
        'instance-data',
    ];

    /**
     * Suffixes reserved for private use. The address checks would catch
     * these anyway once they resolve; refusing the name first avoids even
     * querying for it.
     */
    private const DENIED_SUFFIXES = [
        '.localhost',
        '.local',
        '.localdomain',
        '.internal',
        '.intranet',
        '.lan',
        '.home',
        '.home.arpa',
    ];

    /** Whether this IP literal is a legitimate public destination. */
    public static function isPublicAddress(string $address): bool
    {
        return self::isPublic($address);
    }

    /**
     * Whether a host name is internal by definition or written in a form
     * the transport could read differently (2130706433, 0x7f.1). An IP
     * literal is never reserved here: isPublicAddress() judges it.
     */
    public static function isReservedHost(string $host): bool
    {
        $host = self::normaliseHost($host);

        if ($host === null) {
            return true;
        }

        if (self::parseLiteral($host) !== null) {
            return false;
        }

        return self::looksNumeric($host) || self::isDeniedName($host);
    }

    /**
     * Private addresses reachable only on a developer machine that says so,
     * for an MCP server running on the workstation (ENVIRONMENT=dev and
     * MCP_CONNECTIONS_ALLOW_PRIVATE=1). Never in any other environment.
     */
    public static function allowsPrivateAddresses(): bool
    {
        return strtolower((string) env('ENVIRONMENT', '')) === 'dev'
            && (string) env('MCP_CONNECTIONS_ALLOW_PRIVATE', '') === '1';
    }

    /**
     * @throws BlockedAddressException
     */
    public function check(
        UriInterface $uri,
        bool $httpsOnly = false
    ): ResolvedTarget {
        $scheme = strtolower($uri->getScheme());
        $allowed = $httpsOnly ? ['https'] : ['http', 'https'];

        if (!in_array($scheme, $allowed, true)) {
            // Also what stops file://, gopher:// and the rest of the schemes
            // curl would otherwise happily speak.
            throw new BlockedAddressException(
                $httpsOnly
                    ? 'Only https:// addresses can be used here.'
                    : 'Only http:// and https:// addresses can be fetched.',
                sprintf('scheme "%s" not allowed', self::printable($scheme))
            );
        }

        if ($uri->getUserInfo() !== '') {
            throw new BlockedAddressException(
                'Addresses with a username or password in them cannot be '
                    . 'fetched.',
                'userinfo present in URL'
            );
        }

        $host = self::normaliseHost($uri->getHost());

        if ($host === null) {
            throw new BlockedAddressException(
                'The address is missing a valid host name.',
                sprintf('invalid host "%s"', self::printable($uri->getHost()))
            );
        }

        $literal = self::parseLiteral($host);
        $private = self::allowsPrivateAddresses();

        if ($literal !== null) {
            if (!$private && !self::isPublic($literal)) {
                throw self::unreachable($host, "literal {$literal} is not public");
            }

            return new ResolvedTarget($literal, $literal, true);
        }

        if (self::looksNumeric($host)) {
            // Forms like 2130706433, 0177.0.0.1 or 0x7f.1 are not canonical
            // IPs, so PHP does not treat them as literals -- but libc and curl
            // do, as 127.0.0.1. Refuse the whole family rather than risk
            // reading one differently from the transport.
            throw self::unreachable($host, 'non-canonical numeric host');
        }

        if (!$private && self::isDeniedName($host)) {
            throw self::unreachable($host, 'reserved host name');
        }

        $addresses = self::resolve($host);

        if ($addresses === []) {
            throw self::unreachable($host, 'name did not resolve');
        }

        foreach ($addresses as $address) {
            // Every address, not just the one about to be used: a name that
            // resolves to one public and one private address is refused.
            if (!$private && !self::isPublic($address)) {
                throw self::unreachable($host, "resolves to {$address}");
            }
        }

        return new ResolvedTarget($host, self::prefer($addresses), false);
    }

    /**
     * Lowercase, IDN-encode and syntax-check a host. Null when unusable.
     */
    private static function normaliseHost(string $host): ?string
    {
        // A trailing dot is a valid fully-qualified form and would otherwise
        // let "localhost." slip past the name checks.
        $host = rtrim(strtolower(trim($host)), '.');

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        if ($host === '') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $host;
        }

        if (preg_match('/[^\x20-\x7e]/', $host)) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            if ($ascii === false) {
                return null;
            }

            $host = strtolower($ascii);
        }

        if (!preg_match('/^[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*$/', $host)) {
            return null;
        }

        return $host;
    }

    /**
     * The host as a canonical IP literal, or null when it is a name.
     */
    private static function parseLiteral(string $host): ?string
    {
        $packed = @inet_pton($host);

        if ($packed === false) {
            return null;
        }

        $canonical = inet_ntop($packed);

        if (strlen($packed) === 4 && $canonical !== $host) {
            // Leading zeros and the like. Handled as non-canonical numeric.
            return null;
        }

        return $canonical === false ? null : $canonical;
    }

    private static function looksNumeric(string $host): bool
    {
        foreach (explode('.', $host) as $label) {
            if (!preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $label)) {
                return false;
            }
        }

        return true;
    }

    private static function isDeniedName(string $host): bool
    {
        if (in_array($host, self::DENIED_NAMES, true)) {
            return true;
        }

        foreach (self::DENIED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every A and AAAA address for a name.
     *
     * @return list<string>
     */
    private static function resolve(string $host): array
    {
        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        foreach (is_array($records) ? $records : [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        if ($addresses === []) {
            // Falls back to the system resolver, which also reads the hosts
            // file. Whatever it returns is still checked below; this only
            // widens what can be found, not what is allowed.
            $fallback = @gethostbynamel($host);
            $addresses = is_array($fallback) ? $fallback : [];
        }

        return array_values(array_unique($addresses));
    }

    /**
     * Pick the address to connect to. IPv4 first: a host with both is far
     * more likely to be reachable over it from a typical web server.
     *
     * @param non-empty-list<string> $addresses
     */
    private static function prefer(array $addresses): string
    {
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $address;
            }
        }

        return $addresses[0];
    }

    private static function isPublic(string $address): bool
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return false;
        }

        if (strlen($packed) === 4) {
            return !self::inRanges($packed, self::IPV4_DENIED);
        }

        // An IPv4-mapped IPv6 address (::ffff:a.b.c.d) reaches the IPv4 host
        // it embeds, so it is judged as that host.
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            $embedded = inet_ntop(substr($packed, 12));

            return $embedded !== false && self::isPublic($embedded);
        }

        // Well-known NAT64: an IPv4 destination wearing an IPv6 hat, judged
        // by the IPv4 it carries -- 64:ff9b::a00:1 stays as private as 10.0.0.1.
        if (self::inRanges($packed, ['64:ff9b::/96'])) {
            $embedded = inet_ntop(substr($packed, 12));

            return $embedded !== false && self::isPublic($embedded);
        }

        return self::inRanges($packed, ['2000::/3'])
            && !self::inRanges($packed, self::IPV6_DENIED);
    }

    /**
     * @param list<string> $cidrs
     */
    private static function inRanges(string $packed, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            [$network, $bits] = explode('/', $cidr);
            $networkPacked = inet_pton($network);

            if ($networkPacked === false || strlen($networkPacked) !== strlen($packed)) {
                continue;
            }

            $bits = (int) $bits;
            $bytes = intdiv($bits, 8);

            if (substr($packed, 0, $bytes) !== substr($networkPacked, 0, $bytes)) {
                continue;
            }

            $remainder = $bits % 8;

            if ($remainder === 0) {
                return true;
            }

            $mask = (0xff << (8 - $remainder)) & 0xff;

            if ((ord($packed[$bytes]) & $mask) === (ord($networkPacked[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    private static function unreachable(
        string $host,
        string $reason
    ): BlockedAddressException {
        return new BlockedAddressException(
            sprintf(
                '"%s" is not a publicly reachable address, so it was not '
                    . 'fetched.',
                self::printable($host)
            ),
            $reason
        );
    }

    /**
     * Make a value from a URL safe to put in a message.
     */
    private static function printable(string $value): string
    {
        return mb_substr(
            preg_replace('/[^\x21-\x7e]/', '?', $value) ?? '',
            0,
            253
        );
    }
}
