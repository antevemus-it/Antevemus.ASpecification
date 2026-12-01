<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Antevemus\ASpecification\Contracts\Sql\ISqlDialect;
use Antevemus\ASpecification\Contracts\Sql\ISqlPagination;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException;
use Antevemus\ASpecification\Sql\Dialects\SqlDialectFactory;
use Antevemus\ASpecification\Sql\SqlDialect;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * PdoRateLimitStore - The Counters of a Rate Limit over PDO
 *
 * Table `rate_limit_counter` of `resources/sql/rate_limit.ansi.sql` (2.19.0, forward 069, D4), one row per key and
 * start of window (the primary key), in the conventions of the PDO stores of the library: portable parameterized SQL
 * (named placeholders used once each), the table, schema and columns validated as plain identifiers, a column map,
 * the error mode of the connection left untouched, the driver message never repeated (nor the key). One table holds
 * the counters of every policy of the application.
 *
 * The increment is portable, in the mould of PdoLeaseLock (2.16.0), without an upsert of a dialect:
 * - a conditional UPDATE of the row of the key and the window, `SET hits = hits + 1 WHERE counter_key = :key AND
 *   window_start = :start AND hits < :limit` (without the last condition for increment()): the database serializes two
 *   of them on the row and evaluates the condition on the row the first one wrote (PostgreSQL re-checks it on the new
 *   version, InnoDB reads the latest one under its row lock, SQLite has one writer), so the counter never passes the
 *   limit, whatever the number of processes;
 * - when it changed no row, the row is read: at the limit, nothing is counted (null); missing, it is INSERTed with one
 *   hit, and a violation of the primary key means another caller inserted it first, so the UPDATE runs again (a
 *   bounded number of rounds: a row that keeps vanishing, reset at every round, is a RateLimitStoreException);
 * - the INSERT runs inside a SAVEPOINT of its own when the connection is in a transaction, rolled back on the
 *   violation, so that the transaction of the caller goes on (a failed statement aborts a PostgreSQL transaction);
 * - the count answered is the one read after the increment.
 *
 * An upsert per dialect (`INSERT ... ON CONFLICT DO UPDATE ... WHERE hits < :limit`, `ON DUPLICATE KEY UPDATE`) was
 * not chosen: it does not exist in that form on every database of the suite, and MySQL and MariaDB do not tell from its
 * row count whether the conditional branch counted. Count outside a long transaction of the caller: on MySQL and
 * MariaDB the UPDATE of a transaction holds a row lock that makes the other callers wait for its commit.
 *
 * purgeBefore() (IRateLimitStoreRetention) reads the keys of a batch with the row limit of the dialect, the earliest end
 * first, and deletes them by list in chunks of PURGE_CHUNK; it is served by the unique index uq_rate_limit_expires
 * (expires_at, counter_key, window_start) of the DDL.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class PdoRateLimitStore implements IRateLimitStore, IRateLimitStoreRetention
{
    /** Default table name, mirroring the reference DDL. */
    public const DEFAULT_TABLE = 'rate_limit_counter';

    /** Canonical columns of the table, in DDL order. */
    public const COLUMNS = ['counter_key', 'window_start', 'hits', 'expires_at'];

    /** Largest list of counters of one DELETE of purgeBefore() (two parameters each). */
    public const PURGE_CHUNK = 250;

    /** Rounds of UPDATE, read and INSERT before an increment gives up (each round that fails saw another writer). */
    public const MAX_ROUNDS = 16;

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** Prefix of the savepoint of an INSERT inside the caller's transaction (a number makes each one unique). */
    private const SAVEPOINT = 'aspec_rate_limit_';

    /** Savepoints taken by this process: MySQL replaces a savepoint of the same name, so each one gets its own. */
    private static int $savepoints = 0;

    private readonly string $table;

    /** @var array<string, string> Canonical column => real column */
    private readonly array $columns;

    private readonly ISqlDialect&ISqlPagination $dialect;

    /**
     * @param PDO $pdo Connection to the database holding the table (its error mode is left untouched)
     * @param string $table Table name
     * @param string $schema Optional schema (or database) qualifying the table; '' = unqualified
     * @param array<string, string> $columns Real column by canonical column (COLUMNS); missing ones keep their name
     * @throws InvalidArgumentException When a name is not a plain SQL identifier or a column is unknown
     * @throws \Antevemus\ASpecification\Sql\Exceptions\UnsupportedSqlOperationException When the driver's dialect does
     *         not implement ISqlPagination
     */
    public function __construct(private readonly PDO $pdo, string $table = self::DEFAULT_TABLE, string $schema = '', array $columns = [])
    {
        foreach (['table' => $table, 'schema' => $schema] as $kind => $name) {
            if (($kind === 'table' || $name !== '') && preg_match(self::IDENTIFIER, $name) !== 1) {
                throw new InvalidArgumentException(sprintf('Rate limit %s "%s" is not a plain SQL identifier.', $kind, $name));
            }
        }
        $this->table = $schema !== '' ? $schema . '.' . $table : $table;
        $map = array_combine(self::COLUMNS, self::COLUMNS);
        foreach ($columns as $column => $real) {
            if (!is_string($column) || !isset($map[$column])) {
                throw new InvalidArgumentException(sprintf('Unknown rate limit column "%s". Expected one of: %s.', (string) $column, implode(', ', self::COLUMNS)));
            }
            if (!is_string($real) || preg_match(self::IDENTIFIER, $real) !== 1) {
                throw new InvalidArgumentException(sprintf('Rate limit column "%s" (canonical %s) is not a plain SQL identifier.', is_string($real) ? $real : get_debug_type($real), $column));
            }
            $map[$column] = $real;
        }
        $this->columns = $map;
        $this->dialect = SqlDialectFactory::createPaginating(SqlDialect::fromDriver((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), self::class);
    }

    /** The connection. */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /** Schema-qualified table name. */
    public function getTable(): string
    {
        return $this->table;
    }

    /**
     * Real column name of every canonical column.
     *
     * @return array<string, string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** {@inheritdoc} */
    public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int
    {
        RateLimitStoreSupport::checkIncrement($key, $windowStart, $windowSeconds, $limit);
        if ($limit === 0) {
            return null;
        }

        return $this->add($key, $windowStart, $windowSeconds, $limit);
    }

    /** {@inheritdoc} */
    public function increment(string $key, int $windowStart, int $windowSeconds): int
    {
        RateLimitStoreSupport::checkIncrement($key, $windowStart, $windowSeconds);

        return (int) $this->add($key, $windowStart, $windowSeconds, null);
    }

    /** {@inheritdoc} */
    public function count(string $key, int $windowStart): int
    {
        RateLimitStoreSupport::checkKey($key);
        RateLimitStoreSupport::checkWindowStart($windowStart);

        return $this->read($key, $windowStart, 'count') ?? 0;
    }

    /** {@inheritdoc} */
    public function reset(string $key): void
    {
        RateLimitStoreSupport::checkKey($key);
        $this->execute(sprintf('DELETE FROM %s WHERE %s = :counter_key', $this->table, $this->columns['counter_key']), [':counter_key' => $key], 'reset');
    }

    /** {@inheritdoc} */
    public function purgeBefore(DateTimeImmutable $before, int $limit = 1000): int
    {
        RateLimitStoreSupport::checkPurgeLimit($limit);
        $c = $this->columns;
        $bound = RateLimitStoreSupport::purgeBound($before);
        $rows = $this->execute(
            $this->dialect->paginate(sprintf(
                'SELECT %s AS counter_key, %s AS window_start FROM %s WHERE %s < :before ORDER BY %s, %s, %s',
                $c['counter_key'],
                $c['window_start'],
                $this->table,
                $c['expires_at'],
                $c['expires_at'],
                $c['counter_key'],
                $c['window_start']
            ), $limit),
            [':before' => $bound],
            'purge'
        )->fetchAll(PDO::FETCH_ASSOC);
        $purged = 0;
        foreach (array_chunk($rows, self::PURGE_CHUNK) as $chunk) {
            $params = [':before' => $bound];
            $pairs = [];
            foreach ($chunk as $i => $row) {
                $row = array_change_key_case($row, CASE_LOWER);
                $params[':key_' . $i] = (string) $row['counter_key'];
                $params[':start_' . $i] = (int) $row['window_start'];
                $pairs[] = sprintf('(%s = :key_%d AND %s = :start_%d)', $c['counter_key'], $i, $c['window_start'], $i);
            }
            $purged += $this->execute(
                sprintf('DELETE FROM %s WHERE %s < :before AND (%s)', $this->table, $c['expires_at'], implode(' OR ', $pairs)),
                $params,
                'purge'
            )->rowCount();
        }

        return $purged;
    }

    /**
     * Every counter (inspection and tests), by key, then by start of window.
     *
     * @return list<array{key: string, window_start: int, hits: int, expires_at: int}>
     * @throws RateLimitStoreException When the store fails
     */
    public function counters(): array
    {
        $c = $this->columns;
        $rows = $this->execute(sprintf(
            'SELECT %s AS counter_key, %s AS window_start, %s AS hits, %s AS expires_at FROM %s ORDER BY %s, %s',
            $c['counter_key'],
            $c['window_start'],
            $c['hits'],
            $c['expires_at'],
            $this->table,
            $c['counter_key'],
            $c['window_start']
        ), [], 'read')->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static function (array $row): array {
            $row = array_change_key_case($row, CASE_LOWER);

            return ['key' => (string) $row['counter_key'], 'window_start' => (int) $row['window_start'], 'hits' => (int) $row['hits'], 'expires_at' => (int) $row['expires_at']];
        }, $rows);
    }

    /**
     * The increment: the conditional UPDATE, the read, the INSERT, in rounds.
     *
     * @param int|null $limit The ceiling (tryIncrement()) or none (increment())
     * @return int|null The count after the increment; null at the limit
     * @throws RateLimitStoreException
     */
    private function add(string $key, int $windowStart, int $windowSeconds, ?int $limit): ?int
    {
        $c = $this->columns;
        $operation = $limit === null ? 'increment' : 'try increment';
        $sql = sprintf(
            'UPDATE %s SET %s = %s + 1, %s = :expires_at WHERE %s = :counter_key AND %s = :window_start',
            $this->table,
            $c['hits'],
            $c['hits'],
            $c['expires_at'],
            $c['counter_key'],
            $c['window_start']
        );
        $params = [':expires_at' => $windowStart + $windowSeconds, ':counter_key' => $key, ':window_start' => $windowStart];
        if ($limit !== null) {
            $sql .= sprintf(' AND %s < :limit', $c['hits']);
            $params[':limit'] = $limit;
        }
        for ($round = 1; $round <= self::MAX_ROUNDS; $round++) {
            if ($this->execute($sql, $params, $operation)->rowCount() > 0) {
                return max(1, (int) $this->read($key, $windowStart, $operation));
            }
            $hits = $this->read($key, $windowStart, $operation);
            if ($hits !== null) {
                if ($limit !== null && $hits >= $limit) {
                    return null;
                }
                continue;   // below the limit now: another caller changed the row between the UPDATE and the read
            }
            if ($this->insert($key, $windowStart, $windowSeconds, $operation)) {
                return 1;
            }
        }

        throw new RateLimitStoreException(sprintf('Rate limit statement failed: %s on %s gave up after %d rounds, the counter changing under every one.', $operation, $this->table, self::MAX_ROUNDS));
    }

    /**
     * The hits of the counter of a key and a window; null without a row.
     *
     * @throws RateLimitStoreException
     */
    private function read(string $key, int $windowStart, string $operation): ?int
    {
        $c = $this->columns;
        $value = $this->execute(
            sprintf('SELECT %s FROM %s WHERE %s = :counter_key AND %s = :window_start', $c['hits'], $this->table, $c['counter_key'], $c['window_start']),
            [':counter_key' => $key, ':window_start' => $windowStart],
            $operation
        )->fetchColumn();

        return $value === false || $value === null ? null : (int) $value;
    }

    /**
     * Inserts the counter with one hit; false when another caller inserted it first.
     *
     * @throws RateLimitStoreException When the INSERT fails for another reason
     */
    private function insert(string $key, int $windowStart, int $windowSeconds, string $operation): bool
    {
        $c = $this->columns;
        $savepoint = $this->pdo->inTransaction() ? self::SAVEPOINT . ++self::$savepoints : null;
        if ($savepoint !== null) {
            $this->exec('SAVEPOINT ' . $savepoint, $operation);
        }
        try {
            $this->execute(
                sprintf('INSERT INTO %s (%s, %s, %s, %s) VALUES (:counter_key, :window_start, :hits, :expires_at)', $this->table, $c['counter_key'], $c['window_start'], $c['hits'], $c['expires_at']),
                [':counter_key' => $key, ':window_start' => $windowStart, ':hits' => 1, ':expires_at' => $windowStart + $windowSeconds],
                $operation
            );
        } catch (RateLimitStoreException $e) {
            if ($savepoint !== null) {
                $this->exec('ROLLBACK TO SAVEPOINT ' . $savepoint, $operation);
            }
            if ($e->isIntegrityViolation()) {
                return false;
            }
            throw $e;
        }
        if ($savepoint !== null) {
            $this->exec('RELEASE SAVEPOINT ' . $savepoint, $operation);
        }

        return true;
    }

    /**
     * Runs a parameterized statement.
     *
     * @param array<string, string|int> $params Named parameters
     * @throws RateLimitStoreException When the driver reports an error (without its message)
     */
    private function execute(string $sql, array $params, string $operation): PDOStatement
    {
        try {
            $statement = $this->pdo->prepare($sql);
            if (!$statement instanceof PDOStatement) {
                throw $this->failure($this->pdo->errorInfo(), $operation);
            }
            foreach ($params as $placeholder => $value) {
                $statement->bindValue($placeholder, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            if (!$statement->execute()) {
                throw $this->failure($statement->errorInfo(), $operation);
            }
        } catch (PDOException $e) {
            throw $this->failure(self::infoOf($e), $operation);
        }

        return $statement;
    }

    /**
     * Runs a statement without parameters through PDO::exec() (the savepoints, which the prepared statement protocol
     * of MySQL may refuse).
     *
     * @throws RateLimitStoreException
     */
    private function exec(string $sql, string $operation): void
    {
        try {
            if ($this->pdo->exec($sql) === false) {
                throw $this->failure($this->pdo->errorInfo(), $operation);
            }
        } catch (PDOException $e) {
            throw $this->failure(self::infoOf($e), $operation);
        }
    }

    /** @return array<int, mixed> */
    private static function infoOf(PDOException $e): array
    {
        return is_array($e->errorInfo) ? $e->errorInfo : [is_string($e->getCode()) ? $e->getCode() : null];
    }

    /**
     * @param array<int, mixed> $errorInfo PDO errorInfo() triple
     */
    private function failure(array $errorInfo, string $operation): RateLimitStoreException
    {
        $state = isset($errorInfo[0]) && $errorInfo[0] !== '' ? (string) $errorInfo[0] : null;
        $code = isset($errorInfo[1]) ? (string) $errorInfo[1] : null;

        return new RateLimitStoreException(sprintf(
            'Rate limit statement failed: %s on %s (SQLSTATE %s, driver code %s). The driver message is not repeated.',
            $operation,
            $this->table,
            $state ?? 'unknown',
            $code ?? 'unknown'
        ), $state, $code);
    }
}
