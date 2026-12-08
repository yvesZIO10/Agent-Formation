<?php

declare(strict_types=1);

namespace Assistant\Application;

use InvalidArgumentException;

/**
 * Lot 16, PR 16.2: Strict enterprise domain allowlist policy for the Copilot browser extension.
 * Ensures the extension and resolver only operate on explicitly approved business tool domains
 * (e.g. `crm.acme.com` or `*.salesforce.com`) — never on personal webmail, banking, or arbitrary sites.
 */
final class CopilotDomainPolicy
{
    public const MAX_DOMAINS = 50;

    /**
     * Normalizes a single domain entry (`https://crm.acme.com/path` -> `crm.acme.com`,
     * `*.SalesForce.com` -> `*.salesforce.com`). Rejects overly broad wildcards (`*`, `*.com`),
     * IP addresses, or malformed hostnames.
     */
    public static function normalizeDomainPattern(string $raw): string
    {
        $trimmed = strtolower(trim($raw));
        if ($trimmed === '') {
            throw new InvalidArgumentException('Le domaine ne peut pas être vide.');
        }

        // Allow pasting a full URL like https://crm.acme.com/invoices
        if (str_contains($trimmed, '://')) {
            $host = parse_url($trimmed, PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                throw new InvalidArgumentException("Domaine invalide : {$raw}");
            }
            $trimmed = strtolower(trim($host));
        } else {
            // Strip any accidental path or port
            $trimmed = explode('/', $trimmed, 2)[0];
            $trimmed = explode(':', $trimmed, 2)[0];
            $trimmed = rtrim($trimmed, '.');
        }

        $isWildcard = str_starts_with($trimmed, '*.');
        $base = $isWildcard ? substr($trimmed, 2) : $trimmed;

        if ($base === '' || strlen($base) > 253) {
            throw new InvalidArgumentException("Domaine invalide : {$raw}");
        }

        // Disallow raw IPv4/IPv6 addresses in enterprise domain allowlists
        if (filter_var($base, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException("Les adresses IP ne sont pas autorisées dans la liste blanche : {$raw}");
        }

        // Must have at least one dot (e.g. acme.com, crm.acme.com) — blocks `*`, `*.com`, `localhost`
        $labels = explode('.', $base);
        if (count($labels) < 2) {
            throw new InvalidArgumentException("Indiquez un nom de domaine complet (ex. crm.entreprise.com) : {$raw}");
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63 || preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label) !== 1) {
                throw new InvalidArgumentException("Domaine invalide : {$raw}");
            }
        }

        return $isWildcard ? '*.' . $base : $base;
    }

    /**
     * Normalizes, validates, and deduplicates an enterprise domain allowlist.
     *
     * @param array<int,mixed> $rawDomains
     * @return list<string>
     */
    public static function normalizeDomainList(array $rawDomains): array
    {
        $out = [];
        foreach ($rawDomains as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $trimmed = trim($entry);
            if ($trimmed === '') {
                continue;
            }
            $norm = self::normalizeDomainPattern($trimmed);
            if (!in_array($norm, $out, true)) {
                $out[] = $norm;
            }
        }

        if (count($out) > self::MAX_DOMAINS) {
            throw new InvalidArgumentException(sprintf('Maximum %d domaines autorisés par entreprise.', self::MAX_DOMAINS));
        }

        return $out;
    }

    /**
     * Checks whether a normalized host (`crm.acme.com`) matches any entry in the allowlist.
     * Wildcard `*.acme.com` matches `crm.acme.com` and `a.b.acme.com`, and also `acme.com` itself?
     * No — strictly subdomains (`crm.acme.com`) to prevent accidental over-matching, unless `acme.com` is listed.
     *
     * @param list<string> $allowedDomains
     */
    public static function isHostAllowed(?string $host, array $allowedDomains): bool
    {
        if ($host === null || $host === '' || $allowedDomains === []) {
            return false;
        }

        $cleanHost = strtolower(rtrim(trim($host), '.'));
        if ($cleanHost === '') {
            return false;
        }

        foreach ($allowedDomains as $pattern) {
            $p = strtolower(trim($pattern));
            if ($p === '') {
                continue;
            }
            if ($p === $cleanHost) {
                return true;
            }
            if (str_starts_with($p, '*.')) {
                $suffix = substr($p, 1); // ".acme.com"
                if (strlen($cleanHost) > strlen($suffix) && str_ends_with($cleanHost, $suffix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
