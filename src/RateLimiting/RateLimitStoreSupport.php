<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * RateLimitStoreSupport - Shared Rules of the Rate Limit Stores
 *
 * The arguments of IRateLimitStore and IRateLimitStoreRetention, checked alike by InMemoryRateLimitStore and
 * PdoRateLimitStore (2.19.0, forward 069, D4), and the instant of a purge as the whole second the ends of the windows
 * are compared with. No message quotes a key.
 *
 * @internal
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RateLimitStoreSupport
{
    /** A key: printable ASCII without spaces, 1 to IRateLimitStore::MAX_KEY_LENGTH characters. */
    private const KEY = '/^[\x21-\x7E]{1,64}$/';

    private function __construct()
    {
    }

    /**
     * @throws InvalidArgumentException When the key is empty, too long or not printable ASCII without spaces
     */
    public static function checkKey(string $key): void
    {
        if (preg_match(self::KEY, $key) !== 1) {
            throw new InvalidArgumentException(sprintf('The key of a rate limit counter must have 1 to %d printable ASCII characters without spaces (%d bytes given).', IRateLimitStore::MAX_KEY_LENGTH, strlen($key)));
        }
    }

    /**
     * @throws InvalidArgumentException When the start of a window is negative
     */
    public static function checkWindowStart(int $windowStart): void
    {
        if ($windowStart < 0) {
            throw new InvalidArgumentException(sprintf('The start of a rate limit window must be at least 0, %d given.', $windowStart));
        }
    }

    /**
     * @throws InvalidArgumentException When a window is below 1 second
     */
    private static function checkWindowSeconds(int $windowSeconds): void
    {
        if ($windowSeconds < 1) {
            throw new InvalidArgumentException(sprintf('The length of a rate limit window must be at least 1 second, %d given.', $windowSeconds));
        }
    }

    /**
     * @throws InvalidArgumentException When a limit is negative
     */
    private static function checkLimit(int $limit): void
    {
        if ($limit < 0) {
            throw new InvalidArgumentException(sprintf('The limit of a rate limit counter must be at least 0, %d given.', $limit));
        }
    }

    /**
     * Checks the arguments of an increment.
     *
     * @throws InvalidArgumentException
     */
    public static function checkIncrement(string $key, int $windowStart, int $windowSeconds, ?int $limit = null): void
    {
        self::checkKey($key);
        self::checkWindowStart($windowStart);
        self::checkWindowSeconds($windowSeconds);
        if ($limit !== null) {
            self::checkLimit($limit);
        }
    }

    /**
     * @throws InvalidArgumentException When the batch of a purge is below 1
     */
    public static function checkPurgeLimit(int $limit): void
    {
        if ($limit < 1) {
            throw new InvalidArgumentException(sprintf('The limit must be at least 1, %d given.', $limit));
        }
    }

    /**
     * The whole second a purge compares the ends of the windows with: a window ending at the second E (an int) ended
     * strictly before $before when E < the returned value (the ceiling of $before).
     */
    public static function purgeBound(DateTimeImmutable $before): int
    {
        return $before->getTimestamp() + ((int) $before->format('u') > 0 ? 1 : 0);
    }
}
