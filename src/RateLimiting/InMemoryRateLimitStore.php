<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use DateTimeImmutable;

/**
 * InMemoryRateLimitStore - The Counters of a Rate Limit in an Array of the Process
 *
 * The reference IRateLimitStore and IRateLimitStoreRetention (2.19.0, forward 069, D4): for tests, for a single
 * long-running process, and as the model the PDO store is compared with (the same battery, the same answers). Its
 * counters live as long as the instance; under PHP-FPM each request has its own, so it limits nothing across requests:
 * share counters through PdoRateLimitStore.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class InMemoryRateLimitStore implements IRateLimitStore, IRateLimitStoreRetention
{
    /** @var array<string, array<int, array{hits: int, expires_at: int}>> key => window start => counter */
    private array $counters = [];

    /** {@inheritdoc} */
    public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int
    {
        RateLimitStoreSupport::checkIncrement($key, $windowStart, $windowSeconds, $limit);
        if (($this->counters[$key][$windowStart]['hits'] ?? 0) >= $limit) {
            return null;
        }

        return $this->add($key, $windowStart, $windowSeconds);
    }

    /** {@inheritdoc} */
    public function increment(string $key, int $windowStart, int $windowSeconds): int
    {
        RateLimitStoreSupport::checkIncrement($key, $windowStart, $windowSeconds);

        return $this->add($key, $windowStart, $windowSeconds);
    }

    /** {@inheritdoc} */
    public function count(string $key, int $windowStart): int
    {
        RateLimitStoreSupport::checkKey($key);
        RateLimitStoreSupport::checkWindowStart($windowStart);

        return $this->counters[$key][$windowStart]['hits'] ?? 0;
    }

    /** {@inheritdoc} */
    public function reset(string $key): void
    {
        RateLimitStoreSupport::checkKey($key);
        unset($this->counters[$key]);
    }

    /** {@inheritdoc} */
    public function purgeBefore(DateTimeImmutable $before, int $limit = 1000): int
    {
        RateLimitStoreSupport::checkPurgeLimit($limit);
        $bound = RateLimitStoreSupport::purgeBound($before);
        $ended = [];
        foreach ($this->counters as $key => $windows) {
            foreach ($windows as $start => $counter) {
                if ($counter['expires_at'] < $bound) {
                    $ended[] = [$counter['expires_at'], (string) $key, $start];
                }
            }
        }
        usort($ended, static fn(array $a, array $b): int => $a[0] <=> $b[0] ?: strcmp($a[1], $b[1]) ?: $a[2] <=> $b[2]);
        $removed = 0;
        foreach (array_slice($ended, 0, $limit) as [, $key, $start]) {
            unset($this->counters[$key][$start]);
            if ($this->counters[$key] === []) {
                unset($this->counters[$key]);
            }
            $removed++;
        }

        return $removed;
    }

    /**
     * Every counter (inspection and tests), by key in byte order, then by start of window.
     *
     * @return list<array{key: string, window_start: int, hits: int, expires_at: int}>
     */
    public function counters(): array
    {
        $rows = [];
        foreach ($this->counters as $key => $windows) {
            foreach ($windows as $start => $counter) {
                $rows[] = ['key' => (string) $key, 'window_start' => $start, 'hits' => $counter['hits'], 'expires_at' => $counter['expires_at']];
            }
        }
        usort($rows, static fn(array $a, array $b): int => strcmp($a['key'], $b['key']) ?: $a['window_start'] <=> $b['window_start']);

        return $rows;
    }

    private function add(string $key, int $windowStart, int $windowSeconds): int
    {
        $hits = ($this->counters[$key][$windowStart]['hits'] ?? 0) + 1;
        $this->counters[$key][$windowStart] = ['hits' => $hits, 'expires_at' => $windowStart + $windowSeconds];

        return $hits;
    }
}
