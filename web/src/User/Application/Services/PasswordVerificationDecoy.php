<?php

declare(strict_types=1);

namespace User\Application\Services;

use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;

/**
 * Spends the cost of a real password check when no account matches, so the
 * response time of a login attempt does not reveal whether an email exists.
 *
 * The decoy hash is derived from random bytes that are never kept, generated
 * with the same algorithm and cost as account passwords, and cached so the
 * expensive generation happens once per server, not once per request.
 * The outcome of the comparison is deliberately never returned: nothing can
 * be authenticated against the decoy.
 */
class PasswordVerificationDecoy
{
    private const CACHE_KEY = 'security.password_verification_decoy';

    private ?string $hash = null;

    public function __construct(
        private ?CacheItemPoolInterface $cache = null,
    ) {
    }

    /**
     * Performs one password comparison against the decoy hash and discards
     * the result.
     */
    public function verify(string $password): void
    {
        password_verify($password, $this->hash());
    }

    private function hash(): string
    {
        if ($this->hash !== null) {
            return $this->hash;
        }

        $cached = $this->readCache();
        if ($cached !== null) {
            return $this->hash = $cached;
        }

        // Same algorithm and cost as UserEntity::setPassword(), so the decoy
        // comparison takes the same time as a genuine one.
        $hash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $this->writeCache($hash);

        return $this->hash = $hash;
    }

    private function readCache(): ?string
    {
        if ($this->cache === null) {
            return null;
        }

        try {
            $value = $this->cache->getItem(self::CACHE_KEY)->get();
        } catch (InvalidArgumentException) {
            return null;
        }

        // A hash produced with another algorithm or cost (for example after
        // a PHP upgrade changed PASSWORD_DEFAULT) would not match the timing
        // of current account hashes: regenerate it.
        if (!is_string($value) || password_needs_rehash($value, PASSWORD_DEFAULT)) {
            return null;
        }

        return $value;
    }

    private function writeCache(string $hash): void
    {
        if ($this->cache === null) {
            return;
        }

        try {
            $item = $this->cache->getItem(self::CACHE_KEY);
        } catch (InvalidArgumentException) {
            return;
        }

        $this->cache->save($item->set($hash));
    }
}
