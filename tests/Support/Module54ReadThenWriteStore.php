<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\RateLimiting\IRateLimitStore;
use PDO;
use PDOException;

/**
 * Module54ReadThenWriteStore - The Negative Control of the Concurrency Proof of Module 54 (2.19.0, forward 069, D8)
 *
 * A store over the table of resources/sql/rate_limit.ansi.sql that does what some of the hand-made limiters measured at
 * the real consumer do: it READS the counter, decides, and only then WRITES the new count (an absolute value), with a
 * pause in between that stands for the latency of a real request. Two processes that read the same count both pass and
 * both write the same value: the limit is passed and increments are lost. The concurrency proof of Module 54 must reject
 * it; if it ever passed, the proof would not be proving anything.
 *
 * Only tryIncrement() and count() are used by the proof; the rest is the plainest code that keeps the interface.
 *
 * @version 2.19.0
 */
final class Module54ReadThenWriteStore implements IRateLimitStore
{
    /**
     * @param int $pauseMicroseconds The pause between the read and the write
     */
    public function __construct(private readonly PDO $pdo, private readonly int $pauseMicroseconds = 2000)
    {
    }

    public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int
    {
        $hits = $this->count($key, $windowStart);
        if ($hits >= $limit) {
            return null;
        }
        usleep($this->pauseMicroseconds);
        $this->write($key, $windowStart, $windowSeconds, $hits + 1);

        return $hits + 1;
    }

    public function increment(string $key, int $windowStart, int $windowSeconds): int
    {
        $hits = $this->count($key, $windowStart) + 1;
        $this->write($key, $windowStart, $windowSeconds, $hits);

        return $hits;
    }

    public function count(string $key, int $windowStart): int
    {
        $statement = $this->pdo->prepare('SELECT hits FROM rate_limit_counter WHERE counter_key = ? AND window_start = ?');
        $statement->execute([$key, $windowStart]);
        $value = $statement->fetchColumn();

        return $value === false ? 0 : (int) $value;
    }

    public function reset(string $key): void
    {
        $this->pdo->prepare('DELETE FROM rate_limit_counter WHERE counter_key = ?')->execute([$key]);
    }

    private function write(string $key, int $windowStart, int $windowSeconds, int $hits): void
    {
        $update = $this->pdo->prepare('UPDATE rate_limit_counter SET hits = ? WHERE counter_key = ? AND window_start = ?');
        $update->execute([$hits, $key, $windowStart]);
        if ($update->rowCount() > 0) {
            return;
        }
        try {
            $this->pdo->prepare('INSERT INTO rate_limit_counter (counter_key, window_start, hits, expires_at) VALUES (?, ?, ?, ?)')
                ->execute([$key, $windowStart, $hits, $windowStart + $windowSeconds]);
        } catch (PDOException) {
            $update->execute([$hits, $key, $windowStart]);
        }
    }
}
