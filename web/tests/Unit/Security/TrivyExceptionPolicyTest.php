<?php

declare(strict_types=1);

namespace Tests\Unit\Security;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * C2-10: every CVE exception of .trivyignore.yaml follows the policy of
 * CONTRIBUTING.md: a justification, a named approver, an expiry within 90
 * days, deadlines that are not all the same day. The CI refuses an entry
 * that lacks one of them.
 */
final class TrivyExceptionPolicyTest extends TestCase
{
    private const MAX_DAYS = 90;

    /** @return list<array<string, mixed>> */
    private static function entries(): array
    {
        $document = Yaml::parseFile(dirname(__DIR__, 3) . '/.trivyignore.yaml');
        $entries = is_array($document['vulnerabilities'] ?? null) ? $document['vulnerabilities'] : [];

        return array_values(array_filter($entries, 'is_array'));
    }

    /**
     * The YAML parser gives a date as a timestamp, a date object or a string.
     *
     * @param array<string, mixed> $entry
     */
    private static function expiryOf(array $entry): string
    {
        $value = $entry['expired_at'] ?? null;

        return match (true) {
            is_int($value) => (new DateTimeImmutable('@' . $value))->format('Y-m-d'),
            $value instanceof \DateTimeInterface => $value->format('Y-m-d'),
            default => trim((string) $value),
        };
    }

    public function testThereAreExceptionsToCheck(): void
    {
        self::assertNotEmpty(self::entries());
    }

    /**
     * @dataProvider exceptions
     * @param array<string, mixed> $entry
     */
    public function testEveryExceptionIsJustifiedApprovedAndTimeBoxed(array $entry): void
    {
        $id = (string) ($entry['id'] ?? '');
        self::assertMatchesRegularExpression('/\A(CVE-\d{4}-\d+|GHSA-[\w-]+)\z/', $id);
        self::assertNotEmpty($entry['paths'] ?? [], $id . ' names no path');
        $statement = (string) ($entry['statement'] ?? '');
        self::assertGreaterThanOrEqual(40, strlen($statement), $id . ' has no justification');
        $approver = trim((string) ($entry['approver'] ?? ''));
        self::assertNotSame('', $approver, $id . ' has no approver');
        self::assertStringNotContainsString('validation PR', $approver, 'an absent review approves nothing');

        $expiry = DateTimeImmutable::createFromFormat('!Y-m-d', self::expiryOf($entry));
        self::assertInstanceOf(DateTimeImmutable::class, $expiry, $id . ' has no expiry date');
        $today = new DateTimeImmutable('today');
        self::assertGreaterThanOrEqual($today, $expiry, $id . ' expired: renew it consciously or fix it');
        self::assertLessThanOrEqual(
            $today->modify('+' . self::MAX_DAYS . ' days'),
            $expiry,
            $id . ' is accepted for more than ' . self::MAX_DAYS . ' days',
        );
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function exceptions(): iterable
    {
        foreach (self::entries() as $entry) {
            yield (string) ($entry['id'] ?? 'entry') => [$entry];
        }
    }

    public function testTheDeadlinesAreStaggered(): void
    {
        $dates = array_unique(array_map(self::expiryOf(...), self::entries()));

        self::assertGreaterThanOrEqual(min(3, count(self::entries())), count($dates), 'all expire the same day');
    }
}
