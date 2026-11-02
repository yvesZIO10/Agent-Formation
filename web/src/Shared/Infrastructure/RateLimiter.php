<?php

declare(strict_types=1);

namespace Shared\Infrastructure;

use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

/**
 * Counts attempts at something in a fixed window of time, for endpoints
 * that are costly or that could be abused to make the server do work on
 * someone's behalf -- such as fetching an address a user typed in.
 *
 * Kept in the application cache, so a limit holds per install rather than
 * per process, and resets if the cache is cleared. Good enough for keeping
 * a button from being hammered; not a security boundary on its own.
 */
final class RateLimiter
{
    public function __construct(
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * Count one attempt.
     *
     * @param string $key What is being limited, and for whom.
     * @param int $max Attempts allowed per window.
     * @param int $seconds The window's length.
     * @return bool False if the limit was already reached; the attempt is
     *  then not counted.
     */
    public function attempt(string $key, int $max, int $seconds): bool
    {
        // PSR-16 keys may not contain {}()/\@: and have a length limit.
        $key = 'rate_limit_' . hash('sha256', $key);
        $now = time();

        try {
            $window = $this->cache->get($key);

            if (
                !is_array($window)
                || !is_int($window['start'] ?? null)
                || !is_int($window['count'] ?? null)
                || $window['start'] + $seconds <= $now
            ) {
                $window = ['start' => $now, 'count' => 0];
            }

            if ($window['count'] >= $max) {
                return false;
            }

            $window['count']++;
            $this->cache->set($key, $window, $window['start'] + $seconds - $now);
        } catch (InvalidArgumentException) {
            // The key is always valid; a cache that fails otherwise should
            // not take the feature down with it.
        }

        return true;
    }
}
