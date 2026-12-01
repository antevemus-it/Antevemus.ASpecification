<?php

declare(strict_types=1);

/**
 * A worker process of Module 54 (2.19.0, forward 069, D8): several of them, started by the module as separate PHP
 * processes, call tryIncrement() on ONE counter of a real database at the same time, each a fixed number of times. Each
 * one counts the increments granted and refused and the largest count it was answered; the module adds them up and
 * checks that the processes together never counted more than the limit. With the mode `naive` the store is the
 * read-then-write negative control (Module54ReadThenWriteStore), which must fail that check.
 *
 *   php rate_limit_worker.php <dsn> <user> <password> <atomic|naive> <key> <window start> <window seconds> <limit>
 *       <attempts> <start unix time> <result file>
 *
 * @version 2.19.0
 */

use Antevemus\ASpecification\RateLimiting\PdoRateLimitStore;
use Antevemus\ASpecification\Tests\Support\Module54ReadThenWriteStore;

require dirname(__DIR__) . '/bootstrap.php';

[, $dsn, $user, $password, $mode, $key, $windowStart, $windowSeconds, $limit, $attempts, $start, $resultFile] = $argv;
$result = ['granted' => 0, 'denied' => 0, 'max' => 0, 'error' => null];
try {
    $pdo = new PDO($dsn, $user === '' ? null : $user, $password === '' ? null : $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 30]);
    if (str_starts_with($dsn, 'sqlite:')) {
        $pdo->exec('PRAGMA busy_timeout = 30000');
    }
    $store = $mode === 'naive' ? new Module54ReadThenWriteStore($pdo) : new PdoRateLimitStore($pdo);
    while (microtime(true) < (float) $start) {
        usleep(500);
    }
    for ($i = 0; $i < (int) $attempts; $i++) {
        $after = $store->tryIncrement($key, (int) $windowStart, (int) $windowSeconds, (int) $limit);
        if ($after === null) {
            $result['denied']++;
        } else {
            $result['granted']++;
            $result['max'] = max($result['max'], $after);
        }
    }
} catch (Throwable $e) {
    $result['error'] = get_class($e) . ': ' . $e->getMessage();
}
file_put_contents($resultFile, json_encode($result));
