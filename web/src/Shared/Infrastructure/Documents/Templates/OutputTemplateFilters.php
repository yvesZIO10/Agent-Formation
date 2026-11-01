<?php

declare(strict_types=1);

namespace Shared\Infrastructure\Documents\Templates;

use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use NumberFormatter;
use Throwable;

/**
 * Formats a value on its way into a document.
 *
 * A contract or an invoice is not deliverable with a raw `2026-03-14` or a
 * bare `1250`, and the author of the layout is the only one who knows which
 * of the two a placeholder holds. They say so in the placeholder itself:
 *
 *     ${signed_at | date:long}      ${amount | currency:EUR}
 *     ${client_name | upper}        ${notes | default:Néant}
 *
 * A filter that cannot make sense of what it is given returns it untouched.
 * Losing a value because it was not the shape a filter expected would be a
 * worse failure than printing it unformatted.
 */
class OutputTemplateFilters
{
    public const DEFAULT_LOCALE = 'en_US';

    /**
     * @param string $spec Everything after the field name, pipes included.
     */
    public function apply(string $value, string $spec, string $locale = self::DEFAULT_LOCALE): string
    {
        foreach (self::parse($spec) as [$name, $argument]) {
            $value = $this->one($value, $name, $argument, $locale);
        }

        return $value;
    }

    /**
     * @return array<int,array{0:string,1:string}>
     */
    public static function parse(string $spec): array
    {
        $filters = [];

        foreach (explode('|', $spec) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            $segments = array_map('trim', explode(':', $part, 2));
            $filters[] = [strtolower($segments[0]), $segments[1] ?? ''];
        }

        return $filters;
    }

    private function one(string $value, string $name, string $argument, string $locale): string
    {
        return match ($name) {
            'upper' => mb_strtoupper($value),
            'lower' => mb_strtolower($value),
            'title' => mb_convert_case($value, MB_CASE_TITLE),
            'trim' => trim($value),
            'default' => trim($value) === '' ? $argument : $value,
            'date' => $this->date($value, $argument, $locale),
            'currency' => $this->currency($value, $argument, $locale),
            'number' => $this->number($value, $argument, $locale),
            'percent' => $this->percent($value, $locale),
            'max' => $this->max($value, (int) $argument),
            default => $value,
        };
    }

    /**
     * Keeps a value inside the room its slot has. Whoever fills the template
     * is told the limit, so this only catches what still overflows — cut at a
     * word, marked with an ellipsis, rather than mid-word off the slide.
     */
    private function max(string $value, int $limit): string
    {
        if ($limit <= 0 || mb_strlen($value) <= $limit) {
            return $value;
        }

        $cut = mb_substr($value, 0, $limit - 1);
        $space = mb_strrpos($cut, ' ');

        if ($space !== false && $space >= $limit / 2) {
            $cut = mb_substr($cut, 0, $space);
        }

        // Not rtrim(): it strips bytes, and the bytes of "–" also end "œ".
        return preg_replace('/[\s,;:.\-–]+$/u', '', $cut) . '…';
    }

    private function date(string $value, string $style, string $locale): string
    {
        $value = trim($value);
        if ($value === '') {
            return $value;
        }

        $date = $this->toDate($value, $locale);
        if ($date === null) {
            // Not a date the author expected it to be. Print what they wrote.
            return $value;
        }

        if (strtolower($style) === 'iso') {
            return $date->format('Y-m-d');
        }

        $formatter = new IntlDateFormatter(
            $this->normalize($locale),
            match (strtolower($style)) {
                'full' => IntlDateFormatter::FULL,
                'medium' => IntlDateFormatter::MEDIUM,
                'short' => IntlDateFormatter::SHORT,
                default => IntlDateFormatter::LONG,
            },
            IntlDateFormatter::NONE
        );

        $formatted = $formatter->format($date);

        return $formatted === false ? $value : $formatted;
    }

    /**
     * Reads a date the way the document's own language writes it.
     *
     * `14/03/2026` is the fourteenth of March to a French reader and nonsense
     * to PHP's parser, which expects the month first. The locale settles the
     * order rather than a guess, which is the whole reason it is carried down
     * here.
     */
    private function toDate(string $value, string $locale): ?DateTimeImmutable
    {
        // ISO is unambiguous in every language.
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            try {
                return new DateTimeImmutable($value);
            } catch (Throwable) {
                return null;
            }
        }

        foreach (
            [
                IntlDateFormatter::SHORT,
                IntlDateFormatter::MEDIUM,
                IntlDateFormatter::LONG,
            ] as $style
        ) {
            $timestamp = (new IntlDateFormatter(
                $this->normalize($locale),
                $style,
                IntlDateFormatter::NONE
            ))->parse($value);

            if (is_int($timestamp) || is_float($timestamp)) {
                return (new DateTimeImmutable('@' . (int) $timestamp))
                    ->setTimezone(new DateTimeZone(date_default_timezone_get()));
            }
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function currency(string $value, string $code, string $locale): string
    {
        $number = $this->toNumber($value);
        if ($number === null) {
            return $value;
        }

        $formatter = new NumberFormatter($this->normalize($locale), NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency(
            $number,
            strtoupper($code) !== '' ? strtoupper($code) : 'EUR'
        );

        return $formatted === false ? $value : $formatted;
    }

    private function number(string $value, string $decimals, string $locale): string
    {
        $number = $this->toNumber($value);
        if ($number === null) {
            return $value;
        }

        $formatter = new NumberFormatter($this->normalize($locale), NumberFormatter::DECIMAL);

        if ($decimals !== '' && ctype_digit($decimals)) {
            $formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, (int) $decimals);
        }

        $formatted = $formatter->format($number);

        return $formatted === false ? $value : $formatted;
    }

    private function percent(string $value, string $locale): string
    {
        $number = $this->toNumber($value);
        if ($number === null) {
            return $value;
        }

        $formatter = new NumberFormatter($this->normalize($locale), NumberFormatter::PERCENT);
        $formatted = $formatter->format($number > 1 ? $number / 100 : $number);

        return $formatted === false ? $value : $formatted;
    }

    /**
     * Accepts what a form or a model actually produces: `1250`, `1 250,50`,
     * `1,250.50`, `€1250`.
     */
    private function toNumber(string $value): ?float
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $cleaned = preg_replace('/[^\d,.\-]/u', '', $value) ?? $value;
        if ($cleaned === '' || !preg_match('/\d/', $cleaned)) {
            return null;
        }

        $lastComma = strrpos($cleaned, ',');
        $lastDot = strrpos($cleaned, '.');

        if ($lastComma !== false && ($lastDot === false || $lastComma > $lastDot)) {
            // A comma sitting last is the decimal separator.
            $cleaned = str_replace(['.', ','], ['', '.'], $cleaned);
        } else {
            $cleaned = str_replace(',', '', $cleaned);
        }

        return is_numeric($cleaned) ? (float) $cleaned : null;
    }

    private function normalize(string $locale): string
    {
        $locale = str_replace('-', '_', trim($locale));

        return $locale !== '' ? $locale : self::DEFAULT_LOCALE;
    }
}
