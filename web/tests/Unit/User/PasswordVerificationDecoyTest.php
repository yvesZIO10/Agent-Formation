<?php

declare(strict_types=1);

namespace Tests\Unit\User;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use User\Application\Services\PasswordVerificationDecoy;

final class PasswordVerificationDecoyTest extends TestCase
{
    private const CACHE_KEY = 'security.password_verification_decoy';

    public function testDecoyHashUsesTheSameAlgorithmAndCostAsAccountPasswords(): void
    {
        $cache = new ArrayAdapter();
        (new PasswordVerificationDecoy($cache))->verify('anything');

        $decoy = $cache->getItem(self::CACHE_KEY)->get();
        $reference = password_hash('reference', PASSWORD_DEFAULT);

        self::assertIsString($decoy);
        self::assertSame(
            password_get_info($reference)['algo'],
            password_get_info($decoy)['algo'],
        );
        self::assertSame(
            password_get_info($reference)['options'],
            password_get_info($decoy)['options'],
        );
        self::assertFalse(password_needs_rehash($decoy, PASSWORD_DEFAULT));
    }

    public function testDecoyIsGeneratedOnceAndReusedFromCache(): void
    {
        $cache = new ArrayAdapter();
        (new PasswordVerificationDecoy($cache))->verify('first');
        $first = $cache->getItem(self::CACHE_KEY)->get();

        (new PasswordVerificationDecoy($cache))->verify('second');
        $second = $cache->getItem(self::CACHE_KEY)->get();

        self::assertNotEmpty($first);
        self::assertSame($first, $second);
    }

    public function testStaleCachedHashWithAnotherCostIsReplaced(): void
    {
        $cache = new ArrayAdapter();
        $stale = password_hash('stale', PASSWORD_BCRYPT, ['cost' => 4]);
        $cache->save($cache->getItem(self::CACHE_KEY)->set($stale));

        (new PasswordVerificationDecoy($cache))->verify('anything');

        $current = $cache->getItem(self::CACHE_KEY)->get();
        self::assertNotSame($stale, $current);
        self::assertFalse(password_needs_rehash($current, PASSWORD_DEFAULT));
    }

    public function testDecoyNeverMatchesTheHistoricalOrTrivialPasswords(): void
    {
        $cache = new ArrayAdapter();
        (new PasswordVerificationDecoy($cache))->verify('password');
        $decoy = (string) $cache->getItem(self::CACHE_KEY)->get();

        foreach (['password', '', 'admin', 'Password1', '123456'] as $guess) {
            self::assertFalse(password_verify($guess, $decoy), $guess);
        }
    }

    public function testWorksWithoutCache(): void
    {
        $decoy = new PasswordVerificationDecoy();
        $decoy->verify('anything');
        $decoy->verify('anything else');

        $this->addToAssertionCount(1);
    }
}
