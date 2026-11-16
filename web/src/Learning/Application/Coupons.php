<?php

declare(strict_types=1);

namespace Learning\Application;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Learning\Domain\Entities\CourseEntity;
use Ramsey\Uuid\Uuid;

/**
 * The coupons of a course on sale (lot 6, palier 6, PR 6): a code, a percentage from 1 to 90 (Paystack does not
 * take 0 F), a last day and a number of uses, both optional. Made by who prepares the sheet of sale, with no check
 * of the super-admin, as a new price. The buyer types the code in the basket; the reduced price is what is paid,
 * kept on the line of the purchase with the price it was taken from, and counted in the revenues.
 */
class Coupons
{
    public const PERCENT_MAX = 90;
    public const USES_MAX = 100_000;

    public function __construct(private Connection $db)
    {
    }

    /**
     * The coupons of a course, the latest first; none while its sheet of sale is not saved.
     *
     * @return list<array<string,mixed>>
     */
    public function of(CourseEntity $course): array
    {
        $listing = $this->listing($course);
        if ($listing === null) {
            return [];
        }

        return array_map(static fn(array $row): array => [
            'id' => Uuid::fromBytes($row['id'])->toString(),
            'code' => $row['code'],
            'percent' => (int) $row['percent'],
            'ends_on' => $row['ends_at'] === null ? null : gmdate('Y-m-d', (int) $row['ends_at']),
            'max_uses' => $row['max_uses'] === null ? null : (int) $row['max_uses'],
            'uses' => (int) $row['uses'],
            'valid' => self::valid($row, time()),
        ], $this->db->fetchAllAssociative('SELECT * FROM listing_coupon WHERE listing_id = ? ORDER BY created_at DESC, id DESC', [$listing], [ParameterType::BINARY]));
    }

    /**
     * A coupon made for this course.
     *
     * @param array<string,mixed> $input
     * @throws InvalidArgumentException
     */
    public function add(CourseEntity $course, array $input): void
    {
        $listing = $this->listing($course) ?? throw new InvalidArgumentException('Save the sheet of sale first.');
        $code = self::normalize($input['code'] ?? null);
        if ($code === null) {
            throw new InvalidArgumentException('A code is 3 to 32 letters, digits or dashes.');
        }
        $percent = $input['percent'] ?? null;
        if (!is_int($percent) || $percent < 1 || $percent > self::PERCENT_MAX) {
            throw new InvalidArgumentException('A reduction is from 1 to 90 %.');
        }
        $endsAt = null;
        if (($input['ends_on'] ?? null) !== null) {
            $day = is_string($input['ends_on']) ? DateTimeImmutable::createFromFormat('!Y-m-d', $input['ends_on'], new DateTimeZone('UTC')) : false;
            if ($day === false || $day->format('Y-m-d') !== $input['ends_on'] || $day->getTimestamp() + 86399 < time()) {
                throw new InvalidArgumentException('The last day is today or later.');
            }
            // Valid the whole of its last day.
            $endsAt = $day->getTimestamp() + 86399;
        }
        $uses = $input['max_uses'] ?? null;
        if ($uses !== null && (!is_int($uses) || $uses < 1 || $uses > self::USES_MAX)) {
            throw new InvalidArgumentException('A number of uses is from 1 to 100000.');
        }
        if ($this->db->fetchOne('SELECT 1 FROM listing_coupon WHERE listing_id = ? AND code = ?', [$listing, $code], [ParameterType::BINARY, ParameterType::STRING])) {
            throw new InvalidArgumentException('This course has a coupon of this code already.');
        }
        $this->db->insert('listing_coupon', [
            'id' => Uuid::uuid7()->getBytes(),
            'listing_id' => $listing,
            'workspace_id' => $course->getWorkspace()->getId()->getValue()->getBytes(),
            'code' => $code,
            'percent' => $percent,
            'ends_at' => $endsAt,
            'max_uses' => $uses,
            'uses' => 0,
            'created_at' => time(),
        ], ['id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY, 'workspace_id' => ParameterType::BINARY]);
    }

    public function remove(CourseEntity $course, string $id): void
    {
        $listing = $this->listing($course);
        if ($listing !== null && Uuid::isValid($id)) {
            $this->db->delete('listing_coupon', ['id' => Uuid::fromString($id)->getBytes(), 'listing_id' => $listing], ['id' => ParameterType::BINARY, 'listing_id' => ParameterType::BINARY]);
        }
    }

    /**
     * What each of these sheets costs with this code, by id: the price paid, the price it was taken from, the
     * coupon. A code that fits none of them is refused; with no code, the prices as they are.
     *
     * @param array<string,int> $prices the prices of the sheets, by id
     * @return array<string,array{price: int, list_price: int, coupon: ?string}>
     * @throws InvalidArgumentException when a code is given and fits none of them
     */
    public function apply(array $prices, mixed $code): array
    {
        $priced = [];
        foreach ($prices as $id => $price) {
            $priced[$id] = ['price' => $price, 'list_price' => $price, 'coupon' => null];
        }
        if ($code === null || $code === '' || $prices === []) {
            return $priced;
        }
        $code = self::normalize($code) ?? throw new InvalidArgumentException('This code is not valid, or no longer.');
        $rows = $this->db->fetchAllAssociative(
            'SELECT * FROM listing_coupon WHERE code = ? AND listing_id IN (?)',
            [$code, array_map(static fn(string $id): string => Uuid::fromString($id)->getBytes(), array_keys($prices))],
            [ParameterType::STRING, ArrayParameterType::BINARY],
        );
        $applied = false;
        foreach ($rows as $row) {
            if (!self::valid($row, time())) {
                continue;
            }
            $id = Uuid::fromBytes($row['listing_id'])->toString();
            // The buyer gains whole francs: the reduction is rounded down.
            $priced[$id] = ['price' => $prices[$id] - intdiv($prices[$id] * (int) $row['percent'], 100), 'list_price' => $prices[$id], 'coupon' => Uuid::fromBytes($row['id'])->toString()];
            $applied = true;
        }
        if (!$applied) {
            throw new InvalidArgumentException('This code is not valid, or no longer.');
        }

        return $priced;
    }

    /** Upper case, letters, digits and dashes, 3 to 32 of them; null otherwise. */
    private static function normalize(mixed $code): ?string
    {
        $code = is_string($code) ? strtoupper(trim($code)) : '';

        return preg_match('/\A[A-Z0-9-]{3,32}\z/', $code) === 1 ? $code : null;
    }

    /** @param array<string,mixed> $row */
    private static function valid(array $row, int $now): bool
    {
        return ($row['ends_at'] === null || (int) $row['ends_at'] >= $now)
            && ($row['max_uses'] === null || (int) $row['uses'] < (int) $row['max_uses']);
    }

    private function listing(CourseEntity $course): ?string
    {
        $id = $this->db->fetchOne('SELECT id FROM listing WHERE course_id = ?', [$course->getId()->getValue()->getBytes()], [ParameterType::BINARY]);

        return is_string($id) ? $id : null;
    }
}
