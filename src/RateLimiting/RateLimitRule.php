<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use InvalidArgumentException;

/**
 * RateLimitRule - At Most `limit` Operations per Fixed Window, per Value of a Partition
 *
 * One rule of a RateLimitPolicy (2.19.0, forward 069, D1):
 * - `name`: stable, it is part of the key of the counter, so changing the limit or the window of a rule (by hand or
 *   in the rule catalog) never empties its counter;
 * - `limit`: the operations allowed in one window, >= 0; 0 is a ban (every check is denied, without a retry delay);
 * - `windowSeconds`: the length of the window, >= 1;
 * - `partition`: the name of the value that separates the counters (`ip`, `user`, `login`, `phone`, ...), read from
 *   the RateLimitContext of each call.
 *
 * The window is fixed and aligned to the clock: the window of an instant `now` (Unix seconds) starts at
 * `floor(now / windowSeconds) * windowSeconds`, so every node and every process counts in the same window. A fixed
 * window admits up to twice the limit around its turn (the limit at the end of one window and again at the start of the
 * next one); several rules over the same partition (5 per minute AND 20 per hour) narrow that, and a sliding window is
 * not part of this version.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class RateLimitRule
{
    /** Longest name of a rule or of a partition, in characters. */
    public const MAX_NAME_LENGTH = 120;

    /**
     * @param string $name Stable name of the rule (1 to 120 characters, not blank)
     * @param int $limit Operations allowed per window (>= 0; 0 = ban)
     * @param int $windowSeconds Length of the window in seconds (>= 1)
     * @param string $partition Name of the value of the context that separates the counters (1 to 120 characters, not blank)
     * @throws InvalidArgumentException When an argument is out of its range
     */
    public function __construct(
        public string $name,
        public int $limit,
        public int $windowSeconds,
        public string $partition
    ) {
        self::checkName('name of a rate limit rule', $name);
        self::checkName(sprintf('partition of rate limit rule "%s"', $name), $partition);
        if ($limit < 0) {
            throw new InvalidArgumentException(sprintf('The limit of rate limit rule "%s" must be at least 0 (0 = ban), %d given.', $name, $limit));
        }
        if ($windowSeconds < 1) {
            throw new InvalidArgumentException(sprintf('The window of rate limit rule "%s" must be at least 1 second, %d given.', $name, $windowSeconds));
        }
    }

    /** Whether the rule is a ban (limit 0): every check is denied. */
    public function isBan(): bool
    {
        return $this->limit === 0;
    }

    /**
     * Start of the window of the instant $now (Unix seconds): `floor(now / windowSeconds) * windowSeconds`.
     */
    public function windowStart(int $now): int
    {
        return $now - ((($now % $this->windowSeconds) + $this->windowSeconds) % $this->windowSeconds);
    }

    /**
     * End of the window of the instant $now (exclusive): the first second of the next window.
     */
    public function windowEnd(int $now): int
    {
        return $this->windowStart($now) + $this->windowSeconds;
    }

    /**
     * @throws InvalidArgumentException When a name is blank or longer than MAX_NAME_LENGTH
     *
     * @internal Shared by the value objects of the namespace
     */
    public static function checkName(string $what, string $name): void
    {
        if (trim($name) === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new InvalidArgumentException(sprintf('The %s must have 1 to %d characters and not be blank, %d given.', $what, self::MAX_NAME_LENGTH, mb_strlen($name)));
        }
    }
}
