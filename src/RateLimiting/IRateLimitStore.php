<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

/**
 * IRateLimitStore - The Counters of the Fixed Windows, Incremented Atomically
 *
 * One counter per key and start of window (2.19.0, forward 069, D4). The RateLimiter gives the key (a hash, from its
 * IRateLimitKeyHasher), the start of the window (Unix seconds, aligned by the rule) and its length; the store never
 * sees a value of a partition.
 *
 * - tryIncrement() is the operation that makes a limit hold under concurrency: it counts only while the counter is
 *   below the limit, in one atomic step, so that any number of processes calling it on one counter never count more
 *   than the limit. It answers the count after its increment, or null when the counter was already at the limit (and
 *   then counts nothing). A limit of 0 always answers null and writes nothing.
 * - increment() counts without a ceiling (RateLimiter::consume(): the failed attempt of a login is counted even past
 *   the limit).
 * - The count answered after an increment includes it; under concurrency it may already include the increments of
 *   other callers that came after it, never a count above the limit for tryIncrement().
 * - A window that started is a new counter: the count of a window is never carried to the next one. The store keeps
 *   the end of each window (start + length) for the retention (IRateLimitStoreRetention).
 *
 * Arguments (checked alike by every store of the library): a key of 1 to MAX_KEY_LENGTH printable ASCII characters
 * without spaces, a start of window >= 0, a window >= 1 second, a limit >= 0. A failure of the storage is a
 * RateLimitStoreException, so that the RateLimiter can apply the onStoreFailure of the policy.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IRateLimitStore
{
    /** Longest key of a counter, in characters (the column of the reference DDL). */
    public const MAX_KEY_LENGTH = 64;

    /**
     * Counts one operation in the window, only when its counter is below $limit, atomically.
     *
     * @param string $key Key of the counter
     * @param int $windowStart Start of the window, Unix seconds (>= 0)
     * @param int $windowSeconds Length of the window (>= 1)
     * @param int $limit Operations allowed in the window (>= 0)
     * @return int|null The count after the increment; null when the counter was at the limit (nothing counted)
     * @throws \InvalidArgumentException When an argument is out of its range
     * @throws \Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException When the store fails
     */
    public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int;

    /**
     * Counts one operation in the window, without a ceiling.
     *
     * @param string $key Key of the counter
     * @param int $windowStart Start of the window, Unix seconds (>= 0)
     * @param int $windowSeconds Length of the window (>= 1)
     * @return int The count after the increment
     * @throws \InvalidArgumentException When an argument is out of its range
     * @throws \Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException When the store fails
     */
    public function increment(string $key, int $windowStart, int $windowSeconds): int;

    /**
     * The operations counted in the window (0 when it has no counter).
     *
     * @param string $key Key of the counter
     * @param int $windowStart Start of the window, Unix seconds (>= 0)
     * @throws \InvalidArgumentException When an argument is out of its range
     * @throws \Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException When the store fails
     */
    public function count(string $key, int $windowStart): int;

    /**
     * Removes every counter of the key, in every window.
     *
     * @param string $key Key of the counter
     * @throws \InvalidArgumentException When the key is out of its range
     * @throws \Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException When the store fails
     */
    public function reset(string $key): void;
}
