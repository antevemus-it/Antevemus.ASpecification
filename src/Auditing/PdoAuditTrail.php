<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

use Antevemus\ASpecification\Util\UlidGenerator;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * PdoAuditTrail - The Change Records in a Table
 *
 * Since 2.20.0 (forward 070, D6). One row per ChangeRecord in the table of the reference DDL
 * (`resources/sql/audit_trail.ansi.sql`), in the conventions of the PDO stores of the library:
 * portable parameterized SQL, the table, schema and columns validated as plain identifiers, a column
 * map, the error mode of the connection left untouched. The identifier of a record is a ULID; the
 * instant is UTC text `Y-m-d H:i:s.u`; the changes and the context are JSON (a string value that is
 * not valid UTF-8, a binary column, goes as `{"$base64": "..."}` and comes back as the same bytes).
 *
 * Give it the connection of the audited repository: record() runs inside the transaction of the
 * write, and the INSERT is rolled back with it. On another connection the atomicity is the
 * caller's.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class PdoAuditTrail implements IReadableAuditTrail
{
    /** Default table name, mirroring the reference DDL. */
    public const DEFAULT_TABLE = 'audit_trail';

    /** Canonical columns of the table, in DDL order. */
    public const COLUMNS = ['audit_id', 'entity_class', 'table_name', 'entity_id', 'operation', 'changes', 'actor', 'context', 'occurred_at'];

    /** Text form of the instants (UTC, fixed width, lexicographically ordered). */
    public const TEXT_FORMAT = 'Y-m-d H:i:s.u';

    /** Key of a binary value in the JSON of the changes. */
    public const BINARY_KEY = '$base64';

    /** Key of the JSON object that stands for RedactedValue (a sensitive column, D11). */
    public const REDACTED_KEY = '$redacted';

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    private readonly string $table;

    /** @var array<string, string> Canonical column => real column */
    private readonly array $columns;

    /**
     * @param PDO $pdo Connection to the database holding the table (its error mode is left untouched)
     * @param string $table Table name
     * @param string $schema Optional schema (or database) qualifying the table; '' = unqualified
     * @param array<string, string> $columns Real column by canonical column (COLUMNS); missing ones keep their name
     * @throws InvalidArgumentException When a name is not a plain SQL identifier or a column is unknown
     */
    public function __construct(private readonly PDO $pdo, string $table = self::DEFAULT_TABLE, string $schema = '', array $columns = [])
    {
        foreach (['table' => $table, 'schema' => $schema] as $kind => $name) {
            if (($kind === 'table' || $name !== '') && preg_match(self::IDENTIFIER, $name) !== 1) {
                throw new InvalidArgumentException(sprintf('Audit trail %s "%s" is not a plain SQL identifier.', $kind, $name));
            }
        }
        $this->table = $schema !== '' ? $schema . '.' . $table : $table;
        $map = array_combine(self::COLUMNS, self::COLUMNS);
        foreach ($columns as $column => $real) {
            if (!is_string($column) || !isset($map[$column])) {
                throw new InvalidArgumentException(sprintf('Unknown audit trail column "%s". Expected one of: %s.', (string) $column, implode(', ', self::COLUMNS)));
            }
            if (!is_string($real) || preg_match(self::IDENTIFIER, $real) !== 1) {
                throw new InvalidArgumentException(sprintf('Audit trail column "%s" (canonical %s) is not a plain SQL identifier.', is_string($real) ? $real : get_debug_type($real), $column));
            }
            $map[$column] = $real;
        }
        $this->columns = $map;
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

    /**
     * {@inheritdoc}
     *
     * @throws RuntimeException When the record cannot be encoded or the driver refuses the INSERT (the message never repeats the values)
     */
    public function record(ChangeRecord $change): void
    {
        $values = [
            'audit_id' => UlidGenerator::ulid(),
            'entity_class' => $change->entityClass,
            'table_name' => $change->table,
            'entity_id' => $change->entityId,
            'operation' => $change->operation->value,
            'changes' => self::encode(self::encodeValues($change->changes)),
            'actor' => $change->actor,
            'context' => $change->context === [] ? null : self::encode($change->context),
            'occurred_at' => $change->occurredAt->setTimezone(new DateTimeZone('UTC'))->format(self::TEXT_FORMAT),
        ];
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->table,
            implode(', ', array_map(fn(string $c): string => $this->columns[$c], self::COLUMNS)),
            implode(', ', array_map(static fn(string $c): string => ':' . $c, self::COLUMNS))
        );
        $params = [];
        foreach ($values as $column => $value) {
            $params[':' . $column] = $value;
        }
        $this->execute($sql, $params, 'record');
    }

    /** {@inheritdoc} */
    public function recordsOf(string $entityClass, string $entityId): array
    {
        $c = $this->columns;
        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s = :entity_class AND %s = :entity_id ORDER BY %s, %s',
            implode(', ', array_map(static fn(string $name): string => $c[$name], self::COLUMNS)),
            $this->table,
            $c['entity_class'],
            $c['entity_id'],
            $c['occurred_at'],
            $c['audit_id']
        );
        $statement = $this->execute($sql, [':entity_class' => $entityClass, ':entity_id' => $entityId], 'recordsOf');
        $records = [];
        try {
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $records[] = $this->hydrate(array_combine(self::COLUMNS, $row));
            }
        } finally {
            $statement->closeCursor();
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $row Canonical column => value
     */
    private function hydrate(array $row): ChangeRecord
    {
        $changes = self::decodeValues(self::decode((string) $row['changes']));
        $context = $row['context'] === null || $row['context'] === '' ? [] : self::decode((string) $row['context']);
        $operation = ChangeOperation::tryFrom((string) $row['operation']);
        if ($operation === null || !is_array($changes) || !is_array($context)) {
            throw new RuntimeException(sprintf('Audit trail row of %s is not a change record.', (string) $row['entity_class']));
        }
        $at = DateTimeImmutable::createFromFormat('!' . self::TEXT_FORMAT, (string) $row['occurred_at'], new DateTimeZone('UTC'))
            ?: new DateTimeImmutable((string) $row['occurred_at'], new DateTimeZone('UTC'));

        /** @var class-string $class */
        $class = (string) $row['entity_class'];

        return new ChangeRecord($class, (string) $row['table_name'], (string) $row['entity_id'], $operation, $changes, $at, $row['actor'] === null ? null : (string) $row['actor'], $context);
    }

    /**
     * Binary strings (not valid UTF-8) as {"$base64": ...}, recursively.
     */
    private static function encodeValues(mixed $value): mixed
    {
        // RedactedValue is JsonSerializable: json_encode() writes it as {"$redacted": true}
        if (is_string($value) && !mb_check_encoding($value, 'UTF-8')) {
            return [self::BINARY_KEY => base64_encode($value)];
        }
        if (is_array($value)) {
            return array_map(self::encodeValues(...), $value);
        }

        return $value;
    }

    private static function decodeValues(mixed $value): mixed
    {
        if (is_array($value)) {
            if ($value === [self::REDACTED_KEY => true]) {
                return RedactedValue::instance();
            }
            if (array_keys($value) === [self::BINARY_KEY] && is_string($value[self::BINARY_KEY])) {
                return base64_decode($value[self::BINARY_KEY], true);
            }

            return array_map(self::decodeValues(...), $value);
        }

        return $value;
    }

    private static function encode(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            throw new RuntimeException('A change record could not be encoded as JSON.');
        }
    }

    private static function decode(string $json): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('An audit trail row holds invalid JSON.');
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function execute(string $sql, array $params, string $operation): \PDOStatement
    {
        try {
            $statement = $this->pdo->prepare($sql);
            if ($statement === false || $statement->execute($params) === false) {
                throw new RuntimeException(sprintf('The audit trail could not %s (table %s).', $operation === 'record' ? 'store a record' : 'read the records', $this->table));
            }

            return $statement;
        } catch (PDOException $e) {
            throw new RuntimeException(sprintf('The audit trail could not %s (table %s, SQLSTATE %s).', $operation === 'record' ? 'store a record' : 'read the records', $this->table, (string) $e->getCode()));
        }
    }
}
