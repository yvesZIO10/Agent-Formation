<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use User\Application\Services\TotpCodec;

/**
 * Unit tests for RFC 4648 Base32 and RFC 6238 TOTP codec (Lot 11, PR 11.1).
 */
final class TotpCodecTest extends TestCase
{
    /** RFC 6238 Appendix B SHA-1 test secret ("12345678901234567890"). */
    private const RFC_SECRET_BASE32 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testBase32RoundTrip(): void
    {
        $raw = '12345678901234567890';
        $encoded = TotpCodec::base32Encode($raw);
        self::assertSame(self::RFC_SECRET_BASE32, $encoded);
        self::assertSame($raw, TotpCodec::base32Decode($encoded));
        self::assertSame($raw, TotpCodec::base32Decode('gezd gnbv-gy3t qojq gezd gnbv gy3t qojq'));
    }

    public function testBase32RejectsInvalidCharacters(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TotpCodec::base32Decode('INVALID1089');
    }

    public function testRfc6238Sha1Vectors(): void
    {
        // RFC 6238 Table 1 (truncated to 6 digits, T0=0, X=30).
        self::assertSame('287082', TotpCodec::codeForStep(self::RFC_SECRET_BASE32, intdiv(59, 30)));
        self::assertSame('081804', TotpCodec::codeForStep(self::RFC_SECRET_BASE32, intdiv(1111111109, 30)));
        self::assertSame('050471', TotpCodec::codeForStep(self::RFC_SECRET_BASE32, intdiv(1111111111, 30)));
        self::assertSame('005924', TotpCodec::codeForStep(self::RFC_SECRET_BASE32, intdiv(1234567890, 30)));
        self::assertSame('279037', TotpCodec::codeForStep(self::RFC_SECRET_BASE32, intdiv(2000000000, 30)));
    }

    public function testVerifyWindowAndReplayProtection(): void
    {
        $secret = TotpCodec::generateSecret();
        $now = 1_765_000_000;
        $step = intdiv($now, TotpCodec::PERIOD);

        $current = TotpCodec::codeForStep($secret, $step);
        $previous = TotpCodec::codeForStep($secret, $step - 1);
        $tooOld = TotpCodec::codeForStep($secret, $step - 2);

        self::assertSame($step, TotpCodec::verify($secret, $current, $now));
        self::assertSame($step - 1, TotpCodec::verify($secret, $previous, $now));
        self::assertNull(TotpCodec::verify($secret, $tooOld, $now));
        // Replay protection: reusing the same or an older step is refused.
        self::assertNull(TotpCodec::verify($secret, $current, $now, TotpCodec::WINDOW, $step));
        self::assertNull(TotpCodec::verify($secret, $previous, $now, TotpCodec::WINDOW, $step));
        // Next step succeeds cleanly.
        $next = TotpCodec::codeForStep($secret, $step + 1);
        self::assertSame($step + 1, TotpCodec::verify($secret, $next, $now, TotpCodec::WINDOW, $step));
    }

    public function testProvisioningUriAndRecoveryCodes(): void
    {
        $secret = TotpCodec::generateSecret();
        $uri = TotpCodec::provisioningUri($secret, 'awa@entreprise.ci', 'DemoBox');
        self::assertStringStartsWith('otpauth://totp/DemoBox:awa%40entreprise.ci?', $uri);
        self::assertStringContainsString('secret=' . $secret, $uri);
        self::assertStringContainsString('issuer=DemoBox', $uri);

        $codes = TotpCodec::generateRecoveryCodes(8);
        self::assertCount(8, $codes);
        self::assertCount(8, array_unique($codes));
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[A-HJ-NP-Z2-9]{4}-[A-HJ-NP-Z2-9]{4}\z/', $code);
        }
    }
}
