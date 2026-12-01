<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use DateTimeImmutable;

/**
 * IRateLimitStoreRetention - Retention of the Counters of a Rate Limit Store
 *
 * Every window that starts is a new counter, so a store only grows (2.19.0, forward 069, D4). A separate interface, in
 * the shape of the retention interfaces of 2.16.0 (IMessageOutboxRetention), implemented by InMemoryRateLimitStore and
 * PdoRateLimitStore, so that IRateLimitStore stays as small as a store outside the library needs it.
 *
 * Only counters whose window ended strictly before the instant are removed (their end, start + length, is before it):
 * such a counter is never read again. The removal goes in batches of at most $limit counters, the earliest end first
 * (ties by key, then by start), so that one call never becomes a huge DELETE; call it again until it returns less than
 * $limit. A job that runs every few minutes with `new DateTimeImmutable()` is enough.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IRateLimitStoreRetention
{
    /**
     * Removes at most $limit counters whose window ended strictly before $before, the earliest end first.
     *
     * @param DateTimeImmutable $before Counters whose window ended before this instant are removed
     * @param int $limit Largest number of counters removed by this call (>= 1)
     * @return int Number of counters removed
     * @throws \InvalidArgumentException When $limit < 1
     * @throws \Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException When the store fails
     */
    public function purgeBefore(DateTimeImmutable $before, int $limit = 1000): int;
}
