<?php

declare(strict_types=1);

namespace User\Application\Services;

use InvalidArgumentException;

/**
 * Pure RFC 4648 Base32 & RFC 6238 TOTP (HMAC-SHA1, 6 digits, 30s period) codec,
 * plus single-use recovery code generation. Zero external dependencies.
 */
final class TotpCodec
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    /** Number of 30-second steps accepted before and after the current step (±30 s). */
    public const WINDOW = 1;
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    /** Unambiguous 32-char alphabet (no 0/O/1/I) for human-readable recovery codes. */
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** Generates a 160-bit cryptographically random secret encoded as RFC 4648 Base32. */
    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes(max(16, $bytes)));
    }

    public static function base32Encode(string $binary): string
    {
        if ($binary === '') {
            return '';
        }
        $bits = '';
        $len = strlen($binary);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($binary[$i])), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        $bitLen = strlen($bits);
        for ($i = 0; $i < $bitLen; $i += 5) {
            $chunk = substr($bits, $i, 5);
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $out .= self::BASE32_ALPHABET[(int) bindec($chunk)];
        }

        return $out;
    }

    public static function base32Decode(string $encoded): string
    {
        $clean = strtoupper(preg_replace('/[\s=-]+/', '', $encoded) ?? '');
        if ($clean === '') {
            throw new InvalidArgumentException('Secret Base32 vide.');
        }
        $bits = '';
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $pos = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($pos === false) {
                throw new InvalidArgumentException('Caractère Base32 invalide.');
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        $byteCount = intdiv(strlen($bits), 8);
        for ($i = 0; $i < $byteCount; $i++) {
            $out .= chr((int) bindec(substr($bits, $i * 8, 8)));
        }

        return $out;
    }

    /** Computes the 6-digit TOTP code for a given Base32 secret and time step counter. */
    public static function codeForStep(string $base32Secret, int $step): string
    {
        $key = self::base32Decode($base32Secret);
        $counter = pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF);
        $hash = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $binary = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );
        $mod = 10 ** self::DIGITS;

        return str_pad((string) ($binary % $mod), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * Verifies a user-supplied 6-digit TOTP code within ±WINDOW steps of `$timestamp`.
     * Returns the matched time step (for replay protection) or null if invalid.
     */
    public static function verify(
        string $base32Secret,
        string $code,
        ?int $timestamp = null,
        int $window = self::WINDOW,
        ?int $lastUsedStep = null,
    ): ?int {
        $digits = preg_replace('/[\s-]+/', '', trim($code)) ?? '';
        if (preg_match('/\A[0-9]{' . self::DIGITS . '}\z/', $digits) !== 1) {
            return null;
        }
        $now = $timestamp ?? time();
        $currentStep = intdiv($now, self::PERIOD);
        for ($offset = -$window; $offset <= $window; $offset++) {
            $step = $currentStep + $offset;
            if ($step < 0) {
                continue;
            }
            if ($lastUsedStep !== null && $step <= $lastUsedStep) {
                continue;
            }
            $expected = self::codeForStep($base32Secret, $step);
            if (hash_equals($expected, $digits)) {
                return $step;
            }
        }

        return null;
    }

    /** Builds a standard `otpauth://totp/...` URI compatible with Google/Microsoft Authenticator, 1Password, Authy. */
    public static function provisioningUri(string $base32Secret, string $accountLabel, string $issuer = 'DemoBox'): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($accountLabel);

        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            $label,
            rawurlencode($base32Secret),
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD,
        );
    }

    /**
     * Generates `$count` single-use recovery codes formatted as `XXXX-XXXX`.
     *
     * @return list<string>
     */
    public static function generateRecoveryCodes(int $count = 8): array
    {
        $alphabetLen = strlen(self::RECOVERY_ALPHABET);
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = '';
            for ($j = 0; $j < 8; $j++) {
                $raw .= self::RECOVERY_ALPHABET[random_int(0, $alphabetLen - 1)];
            }
            $codes[] = substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
        }

        return $codes;
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', trim($code)) ?? '');
    }
}
