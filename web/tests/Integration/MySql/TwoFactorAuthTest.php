<?php

declare(strict_types=1);

namespace Tests\Integration\MySql;

use Doctrine\DBAL\ParameterType;
use Presentation\Jwt\UserJwt;
use UnexpectedValueException;
use User\Application\Services\TotpCodec;
use User\Domain\ValueObjects\Password;

/**
 * Lot 11, PR 11.1 : End-to-end native TOTP 2FA lifecycle on MySQL —
 * setup, confirmation, recovery codes, login challenge, replay rejection,
 * session cookie rejection for challenge tokens, regeneration, disable, and privacy cleanup.
 */
final class TwoFactorAuthTest extends HttpTestCase
{
    public function testFullTotpLifecycleLoginChallengeReplayAndRecoveryCodes(): void
    {
        $company = $this->company('sec-totp');
        $user = $company->creator;
        $password = 'S3cure!Pass2026';
        $user->setPassword(new Password($password));
        $this->em()->flush();

        // 1. Initially disabled.
        $status = $this->request('GET', '/api/account/two-factor', $user);
        self::assertSame(200, $status->getStatusCode(), (string) $status->getBody());
        $statusData = $this->json($status)['data'];
        self::assertFalse($statusData['enabled']);
        self::assertSame(0, $statusData['recovery_codes_remaining']);
        self::assertTrue($statusData['available']);

        // 2. Begin setup -> returns secret + otpauth URI, still disabled until confirmed.
        $setup = $this->request('POST', '/api/account/two-factor/setup', $user);
        self::assertSame(200, $setup->getStatusCode(), (string) $setup->getBody());
        $setupData = $this->json($setup)['data'];
        $secret = $setupData['secret'];
        self::assertNotEmpty($secret);
        self::assertStringStartsWith('otpauth://totp/DemoBox:', $setupData['otpauth_uri']);

        // Secret stored in DB must be encrypted, never plaintext.
        $rawPending = (string) $this->em()->getConnection()->fetchOne(
            'SELECT pending_secret_enc FROM user_totp WHERE user_id = ?',
            [$user->getId()->getValue()->getBytes()],
            [ParameterType::BINARY],
        );
        self::assertNotSame('', $rawPending);
        self::assertStringNotContainsString($secret, $rawPending);

        // Wrong code during confirmation is refused (422).
        $badConfirm = $this->request('POST', '/api/account/two-factor/confirm', $user, ['code' => '000000']);
        self::assertSame(422, $badConfirm->getStatusCode());

        // 3. Confirm with valid live code (step - 1 so current step remains usable for login test).
        $currentStep = intdiv(time(), TotpCodec::PERIOD);
        $setupCode = TotpCodec::codeForStep($secret, $currentStep - 1);
        $confirmed = $this->request('POST', '/api/account/two-factor/confirm', $user, ['code' => $setupCode]);
        self::assertSame(200, $confirmed->getStatusCode(), (string) $confirmed->getBody());
        $confirmData = $this->json($confirmed)['data'];
        self::assertTrue($confirmData['enabled']);
        $recoveryCodes = $confirmData['recovery_codes'];
        self::assertCount(8, $recoveryCodes);

        // 4. Primary login returns 2FA challenge without setting a session cookie!
        $login = $this->request('POST', '/api/auth/basic', null, [
            'email' => $user->getEmail()->value,
            'password' => $password,
        ]);
        self::assertSame(200, $login->getStatusCode(), (string) $login->getBody());
        $loginBody = $this->json($login);
        self::assertFalse($loginBody['authenticated']);
        self::assertTrue($loginBody['requires_two_factor']);
        $challenge = $loginBody['challenge_token'];
        self::assertNotEmpty($challenge);
        self::assertEmpty($login->getHeader('Set-Cookie'));

        // Defense-in-depth: a challenge JWT can NEVER be accepted as a session token.
        try {
            UserJwt::createFromJwtString($challenge);
            self::fail('Challenge JWT must be rejected by UserJwt::createFromJwtString.');
        } catch (UnexpectedValueException) {
            // Expected.
        }

        // Wrong 2FA code returns 401.
        $wrong2fa = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge,
            'code' => '999999',
        ]);
        self::assertSame(401, $wrong2fa->getStatusCode());

        // 5. Valid current TOTP code completes login and issues session cookie.
        $loginCode = TotpCodec::codeForStep($secret, $currentStep);
        $ok2fa = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge,
            'code' => $loginCode,
        ]);
        self::assertSame(200, $ok2fa->getStatusCode(), (string) $ok2fa->getBody());
        self::assertTrue($this->json($ok2fa)['authenticated']);
        self::assertNotEmpty($ok2fa->getHeader('Set-Cookie'));

        // 6. Replay of the SAME TOTP code is strictly rejected (401).
        $replay = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge,
            'code' => $loginCode,
        ]);
        self::assertSame(401, $replay->getStatusCode());

        // 7. Single-use recovery code works ONCE and cannot be reused.
        $usedRecovery = $recoveryCodes[0];
        $recOk = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge,
            'code' => $usedRecovery,
        ]);
        self::assertSame(200, $recOk->getStatusCode(), (string) $recOk->getBody());
        self::assertTrue($this->json($recOk)['authenticated']);

        $recReplay = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge,
            'code' => $usedRecovery,
        ]);
        self::assertSame(401, $recReplay->getStatusCode());

        // Remaining recovery codes decremented to 7.
        $afterUse = $this->json($this->request('GET', '/api/account/two-factor', $user))['data'];
        self::assertSame(7, $afterUse['recovery_codes_remaining']);

        // 8. Regenerate recovery codes (password + next TOTP step) invalidates old codes.
        $nextStepCode = TotpCodec::codeForStep($secret, $currentStep + 1);
        $regen = $this->request('POST', '/api/account/two-factor/recovery-codes', $user, ['password' => $password, 'code' => $nextStepCode]);
        self::assertSame(200, $regen->getStatusCode(), (string) $regen->getBody());
        $newCodes = $this->json($regen)['data']['recovery_codes'];
        self::assertCount(8, $newCodes);
        self::assertNotSame($recoveryCodes[1], $newCodes[1]);

        // 6th attempt on the same challenge hits the per-challenge rate limit (429).
        $rateLimited = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge,
            'code' => $recoveryCodes[1],
        ]);
        self::assertSame(429, $rateLimited->getStatusCode());

        // Fresh login challenge: old unused recovery code no longer works after regeneration (401).
        $freshLogin = $this->request('POST', '/api/auth/basic', null, [
            'email' => $user->getEmail()->value,
            'password' => $password,
        ]);
        self::assertSame(200, $freshLogin->getStatusCode());
        $challenge2 = $this->json($freshLogin)['challenge_token'];

        $oldUnused = $this->request('POST', '/api/auth/two-factor', null, [
            'challenge_token' => $challenge2,
            'code' => $recoveryCodes[1],
        ]);
        self::assertSame(401, $oldUnused->getStatusCode());

        // 9. Disable requires correct password + valid code.
        $badDisable = $this->request('DELETE', '/api/account/two-factor', $user, [
            'password' => 'WrongPassword!',
            'code' => $newCodes[0],
        ]);
        self::assertSame(422, $badDisable->getStatusCode());

        $disabled = $this->request('DELETE', '/api/account/two-factor', $user, [
            'password' => $password,
            'code' => $newCodes[0],
        ]);
        self::assertSame(200, $disabled->getStatusCode(), (string) $disabled->getBody());
        self::assertFalse($this->json($disabled)['data']['enabled']);

        // Login now succeeds directly without challenge.
        $directLogin = $this->request('POST', '/api/auth/basic', null, [
            'email' => $user->getEmail()->value,
            'password' => $password,
        ]);
        self::assertSame(200, $directLogin->getStatusCode());
        self::assertTrue($this->json($directLogin)['authenticated']);
    }
}
