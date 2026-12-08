<?php

declare(strict_types=1);

namespace Shared\Domain;

/**
 * Lot 14, PR 14.4: Deterministic PII detector & redactor (defense-in-depth on guide.json & metadata).
 * Detects and masks:
 * - Email addresses
 * - IBAN account numbers
 * - Payment card numbers (strict Luhn validation to prevent false positives on order/invoice IDs)
 * - International & local phone numbers
 * - API keys, JWTs, Bearer tokens, and SCIM secrets
 */
final class PiiRedactor
{
    public const MASK = '[PII MASQUÉE]';

    private const EMAIL_RE = '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/';
    private const IBAN_RE = '/\b[A-Z]{2}\d{2}(?:[ \-]?[A-Z0-9]){11,30}\b/';
    private const CARD_CANDIDATE_RE = '/(?<![\d+])(?:\d[ \-]?){13,19}(?!\d)/';
    private const PHONE_RE = '/(?<![\d+])(?:\+\d{1,3}[\s.\-]?)?(?:\(?\d{2,4}\)?[\s.\-]?){2,5}\d{2,4}(?!\d)/';
    private const SECRET_RE = '/\b(?:sk-[A-Za-z0-9_\-]{16,}|ghp_[A-Za-z0-9]{20,}|dbx_scim_[a-f0-9]{16,}|eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}|Bearer\s+[A-Za-z0-9._\-]{16,})\b/';

    /**
     * Validates a candidate digit string using the Luhn checksum algorithm (ISO/IEC 7812).
     */
    public static function isValidLuhn(string $raw): bool
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $len = strlen($digits);
        if ($len < 13 || $len > 19) {
            return false;
        }
        // Reject trivial repeated digits (e.g. 0000000000000000)
        if (preg_match('/\A(\d)\1+\z/', $digits) === 1) {
            return false;
        }

        $sum = 0;
        $alt = false;
        for ($i = $len - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }

        return ($sum % 10) === 0;
    }

    public static function containsPii(string $text): bool
    {
        return self::redactText($text) !== $text;
    }

    public static function redactText(string $text): string
    {
        if ($text === '') {
            return '';
        }

        $out = preg_replace(self::SECRET_RE, self::MASK, $text) ?? $text;
        $out = preg_replace(self::EMAIL_RE, self::MASK, $out) ?? $out;
        $out = preg_replace_callback(self::IBAN_RE, static function (array $m): string {
            $compact = preg_replace('/[\s\-]+/', '', $m[0]) ?? '';
            return strlen($compact) >= 15 && strlen($compact) <= 34 ? self::MASK : $m[0];
        }, $out) ?? $out;

        $out = preg_replace_callback(self::CARD_CANDIDATE_RE, static function (array $m): string {
            return self::isValidLuhn($m[0]) ? self::MASK : $m[0];
        }, $out) ?? $out;

        $out = preg_replace_callback(self::PHONE_RE, static function (array $m): string {
            $digits = preg_replace('/\D+/', '', $m[0]) ?? '';
            $len = strlen($digits);
            $trimmed = trim($m[0]);
            $isIntl = str_starts_with($trimmed, '+');
            $hasFormatting = $isIntl || preg_match('/[\s.\-()]/', $trimmed) === 1;
            $minLen = $isIntl ? 8 : 10;
            if ($hasFormatting && $len >= $minLen && $len <= 15) {
                return self::MASK;
            }

            return $m[0];
        }, $out) ?? $out;

        return $out;
    }

    /**
     * Recursively redacts PII from textual fields of a `guide.json` payload.
     *
     * @param array<string,mixed> $guide
     * @return array<string,mixed>
     */
    public static function redactGuide(array $guide): array
    {
        if (isset($guide['steps']) && is_array($guide['steps'])) {
            foreach ($guide['steps'] as $i => $step) {
                if (!is_array($step)) {
                    continue;
                }
                foreach (['label', 'title', 'text', 'description', 'expected_input'] as $field) {
                    if (isset($step[$field]) && is_string($step[$field])) {
                        $redacted = self::redactText($step[$field]);
                        if ($field === 'expected_input' && $redacted !== $step[$field]) {
                            $step['expected_input'] = null;
                            $step['redacted'] = true;
                        } else {
                            $step[$field] = $redacted;
                        }
                    }
                }
                $guide['steps'][$i] = $step;
            }
        }

        return $guide;
    }
}
