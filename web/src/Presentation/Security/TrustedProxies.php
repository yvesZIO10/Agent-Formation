<?php

declare(strict_types=1);

namespace Presentation\Security;

use InvalidArgumentException;

/**
 * The reverse proxies whose forwarding headers (Forwarded, X-Forwarded-*)
 * may be believed. Configured with TRUSTED_PROXY_IPS: exact IPs or CIDRs,
 * comma separated. An empty configuration trusts nobody, so the application
 * then only sees what the direct peer tells it.
 */
final class TrustedProxies
{
    /** @var list<string> */
    private array $networks = [];

    /**
     * @param list<string>|null $networks null reads TRUSTED_PROXY_IPS
     * @throws InvalidArgumentException when an entry is not an IP or a CIDR
     */
    public function __construct(?array $networks = null)
    {
        if ($networks === null) {
            $networks = explode(',', (string) env('TRUSTED_PROXY_IPS', ''));
        }

        foreach ($networks as $network) {
            $network = trim((string) $network);
            if ($network === '') {
                continue;
            }
            if (!self::isValidNetwork($network)) {
                throw new InvalidArgumentException(
                    'TRUSTED_PROXY_IPS contains an invalid IP or CIDR.'
                );
            }
            $this->networks[] = $network;
        }
    }

    public function isEmpty(): bool
    {
        return $this->networks === [];
    }

    /**
     * Whether the given peer address is one of the trusted proxies.
     */
    public function trusts(string $peer): bool
    {
        $peer = trim($peer, '[]');
        if (!self::isValidIp($peer)) {
            return false;
        }

        foreach ($this->networks as $network) {
            if ($peer === $network || self::isInCidr($peer, $network)) {
                return true;
            }
        }

        return false;
    }

    public static function isValidIp(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) !== false;
    }

    private static function isValidNetwork(string $network): bool
    {
        if (!str_contains($network, '/')) {
            return self::isValidIp($network);
        }

        [$address, $prefix] = array_pad(explode('/', $network, 2), 2, '');
        if (!self::isValidIp($address) || !ctype_digit($prefix)) {
            return false;
        }

        $binary = inet_pton($address);

        return $binary !== false && (int) $prefix <= strlen($binary) * 8;
    }

    private static function isInCidr(string $address, string $cidr): bool
    {
        $range = self::parseCidr($cidr);
        $packed = inet_pton($address);
        if ($range === null || $packed === false || strlen($packed) !== strlen($range['network'])) {
            return false;
        }

        return self::sharesPrefix($packed, $range['network'], $range['prefix']);
    }

    /**
     * @return array{network: string, prefix: int}|null packed network address
     *         and prefix length, null when the CIDR is malformed
     */
    private static function parseCidr(string $cidr): ?array
    {
        $tokens = explode('/', $cidr);
        if (count($tokens) !== 2 || !self::isValidIp($tokens[0]) || !ctype_digit($tokens[1])) {
            return null;
        }

        $network = inet_pton($tokens[0]);
        $prefix = (int) $tokens[1];
        if ($network === false || $prefix > strlen($network) * 8) {
            return null;
        }

        return ['network' => $network, 'prefix' => $prefix];
    }

    private static function sharesPrefix(string $packed, string $network, int $prefix): bool
    {
        $wholeBytes = intdiv($prefix, 8);
        if ($wholeBytes > 0 && substr($packed, 0, $wholeBytes) !== substr($network, 0, $wholeBytes)) {
            return false;
        }

        $remainingBits = $prefix % 8;
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        return (ord($packed[$wholeBytes]) & $mask) === (ord($network[$wholeBytes]) & $mask);
    }
}
