<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Repositories\Pdo\Traits;

use Antevemus\ASpecification\Auditing\ChangeOperation;
use Antevemus\ASpecification\Auditing\ChangeRecord;
use Antevemus\ASpecification\Auditing\Exceptions\AuditTrailMissingException;
use Antevemus\ASpecification\Auditing\IAuditActorProvider;
use Antevemus\ASpecification\Auditing\IAuditTrail;
use Antevemus\ASpecification\Auditing\ISensitiveDataPolicy;
use Antevemus\ASpecification\Auditing\RedactedValue;
use Antevemus\ASpecification\Auditing\SensitiveNamePolicy;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\ColumnMapping;
use Antevemus\ASpecification\Sql\SqlWhereClause;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * PdoChangeTracking - The Change Records of PdoRepository (#[Audited] and onChange())
 *
 * Since 2.20.0 (forward 070). withAuditTrail() and onChange() configure it; the write, removal and set
 * operations call it around their statements, inside their transaction:
 *
 * - D4: the rows of the affected identifiers are read before (identifier and every written column)
 *   and after the statements; in put()/putAll() the read before replaces the existence read of
 *   rowStates(), so the only extra statement is the read after. An entity that is neither #[Audited]
 *   nor listened to by onChange() pays nothing: tracksChanges() is false and no read is added
 * - D3: the operation comes from existence and the soft delete mark before and after (insert;
 *   delete, hard or soft; update with the changed columns only; nothing when nothing changed)
 * - D5: updateWhere(), the compiled removeAll*() and insertAll() read the rows they touch by the
 *   same filter (before) and by identifier (after): one record per row, never a write without one
 * - D8: an #[Audited] entity without a trail is refused before any statement
 * - D9: the listeners of onChange() run after the trail, inside the transaction
 *
 * Like every trait of this folder it holds no state and is used only by PdoRepository, whose private
 * properties it reads and, here, writes.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Repositories\Pdo\Traits
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
trait PdoChangeTracking
{
    /**
     * Gives the trail of the change records of an #[Audited] entity, and optionally who writes
     * (since 2.20.0, forward 070, D6 to D8). Use a trail on the repository's connection (PdoAuditTrail
     * over the same PDO) so the records follow the transaction of the write.
     *
     * @return static
     */
    public function withAuditTrail(IAuditTrail $trail, ?IAuditActorProvider $actors = null): static
    {
        $this->auditTrail = $trail;
        $this->auditActors = $actors;

        return $this;
    }

    /**
     * Adds a policy of sensitive data (since 2.20.0, D11): the columns it recognizes by name, or whose
     * old or new value it recognizes, are recorded as changed with RedactedValue in place of their values,
     * in the trail and in the onChange() records. SensitiveNamePolicy applies by default; replaceDefault
     * drops it (the names given to #[Audited(sensitive:)] still apply).
     *
     * @return static
     */
    public function withSensitiveData(ISensitiveDataPolicy $policy, bool $replaceDefault = false): static
    {
        $this->sensitivePolicies[] = $policy;
        if ($replaceDefault) {
            $this->defaultSensitiveNames = false;
        }
        $this->redactedColumns = null;

        return $this;
    }

    /** The trail given to withAuditTrail(), or null (since 2.20.0). */
    public function getAuditTrail(): ?IAuditTrail
    {
        return $this->auditTrail;
    }

    /**
     * Registers a listener of every change record of this repository, audited or not (since 2.20.0,
     * D9): `fn(ChangeRecord $change, PdoRepository $repository): void`, run after the trail, inside the
     * transaction; an exception rolls the write back. For an entity that is not #[Audited] the record
     * carries every written column.
     *
     * @param callable(ChangeRecord, static): void $listener
     * @return static
     */
    public function onChange(callable $listener): static
    {
        $this->changeListeners[] = Closure::fromCallable($listener);

        return $this;
    }

    /** True when writes are tracked: an #[Audited] entity, or an onChange() listener. */
    private function tracksChanges(): bool
    {
        return $this->auditExcluded !== null || $this->changeListeners !== [];
    }

    /**
     * @throws AuditTrailMissingException When the entity is #[Audited] and there is no trail
     */
    private function assertAuditable(): void
    {
        if ($this->auditExcluded !== null && $this->auditTrail === null) {
            throw new AuditTrailMissingException($this->mapping->getEntityClass());
        }
    }

    /**
     * The rows of some identifiers, keyed by the text of the identifier (as rowStates()). One
     * statement per chunk of the driver's parameter limit.
     *
     * @param array<mixed> $ids Bindable identifiers (any keys)
     * @return array<string, array{id: mixed, row: array<string, mixed>}>
     */
    private function snapshotByIds(array $ids): array
    {
        $rows = [];
        foreach (array_chunk($ids, max(1, $this->limits->maxParameters())) as $chunk) {
            if (count($chunk) === 1) {
                $sql = $this->snapshotSelect() . ' WHERE ' . $this->quote($this->idColumn->column) . ' = :id';
                $params = [':id' => $chunk[0]];
            } else {
                $sql = $this->snapshotSelect() . ' WHERE ' . $this->quote($this->idColumn->column)
                    . ' IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')';
                $params = $chunk;                    // array_chunk() gives lists
            }
            $this->collectSnapshot($this->run($sql, $params), $rows);
        }

        return $rows;
    }

    /**
     * The rows a filter matches (already scoped by the caller), keyed by the text of the identifier.
     *
     * @return array<string, array{id: mixed, row: array<string, mixed>}>
     */
    private function snapshotWhere(SqlWhereClause $where): array
    {
        $rows = [];
        $this->collectSnapshot($this->run($this->snapshotSelect() . $this->whereSql($where), $where->getParameters()), $rows);

        return $rows;
    }

    /**
     * Bindable identifiers of a snapshot.
     *
     * @param array<string, array{id: mixed, row: array<string, mixed>}> $snapshot
     * @return array<string, mixed> Keyed like the snapshot; snapshotByIds() chunks them into lists
     */
    private function snapshotIds(array $snapshot): array
    {
        return array_map(static fn(array $entry): mixed => $entry['id'], $snapshot);
    }

    /** True when a row of a snapshot carries the soft delete mark. */
    private function isTrashedRow(array $row): bool
    {
        return $this->softDelete !== null && $row[$this->softDelete->column] !== null;
    }

    /**
     * Records the changes between two snapshots: one ChangeRecord per row that was inserted, changed
     * or removed, to the trail (#[Audited]) and to the onChange() listeners.
     *
     * @param array<string, array{id: mixed, row: array<string, mixed>}> $before
     * @param array<string, array{id: mixed, row: array<string, mixed>}> $after
     */
    private function recordChanges(array $before, array $after): void
    {
        $actor = $this->auditActors?->actor();
        $context = $this->auditActors?->context() ?? [];
        $at = $this->auditInstant();
        $class = $this->mapping->getEntityClass();
        $table = (string) $this->mapping->getTable();

        foreach (array_keys($before + $after) as $key) {
            $change = $this->changeOf($before[$key]['row'] ?? null, $after[$key]['row'] ?? null);
            if ($change === null) {
                continue;
            }
            $record = new ChangeRecord($class, $table, (string) $key, $change[0], $this->redactChanges($change[1]), $at, $actor, $context);
            if ($this->auditExcluded !== null) {
                $this->auditTrail?->record($record);
            }
            foreach ($this->changeListeners as $listener) {
                $listener($record, $this);
            }
        }
    }

    /**
     * The operation and the changed columns between a row before and after (D3), or null when nothing
     * is to be recorded. Excluded columns are left out.
     *
     * @param array<string, mixed>|null $old
     * @param array<string, mixed>|null $new
     * @return array{0: ChangeOperation, 1: array<string, array{old?: mixed, new?: mixed}>}|null
     */
    private function changeOf(?array $old, ?array $new): ?array
    {
        $excluded = $this->auditExcluded ?? [];
        if ($old === null) {
            if ($new === null) {
                return null;
            }
            $changes = [];
            foreach (array_diff_key($new, $excluded) as $column => $value) {
                $changes[$column] = ['new' => $value];
            }

            return [ChangeOperation::Insert, $changes];
        }
        if ($new === null || (!$this->isTrashedRow($old) && $this->isTrashedRow($new))) {
            $changes = [];
            foreach (array_diff_key($old, $excluded) as $column => $value) {
                $changes[$column] = ['old' => $value];
            }

            return [ChangeOperation::Delete, $changes];
        }
        $changes = [];
        foreach (array_diff_key($new, $excluded) as $column => $value) {
            $previous = $old[$column] ?? null;
            if (!self::sameStoredValue($previous, $value)) {
                $changes[$column] = ['old' => $previous, 'new' => $value];
            }
        }

        return $changes === [] ? null : [ChangeOperation::Update, $changes];
    }

    /** @return list<ISensitiveDataPolicy> */
    private function activeSensitivePolicies(): array
    {
        static $default = null;
        $default ??= new SensitiveNamePolicy();

        return $this->defaultSensitiveNames ? [$default, ...$this->sensitivePolicies] : $this->sensitivePolicies;
    }

    /**
     * Replaces the values of the sensitive columns of a change with RedactedValue (D11): the columns of
     * #[Audited(sensitive:)], the ones a policy recognizes by name, and the ones whose old or new value a
     * policy recognizes.
     *
     * @param array<string, array{old?: mixed, new?: mixed}> $changes
     * @return array<string, array{old?: mixed, new?: mixed}>
     */
    private function redactChanges(array $changes): array
    {
        $policies = $this->activeSensitivePolicies();
        if ($this->redactedColumns === null) {
            $this->redactedColumns = $this->mapping->isAudited() ? array_fill_keys($this->mapping->getAuditSensitiveColumns(), true) : [];
            $class = $this->mapping->getEntityClass();
            foreach ($this->trackedColumns as $column) {
                foreach ($policies as $policy) {
                    if ($policy->isSensitiveColumn($class, $column->column, $column->property)) {
                        $this->redactedColumns[$column->column] = true;
                        break;
                    }
                }
            }
        }
        foreach ($changes as $column => $change) {
            if (!isset($this->redactedColumns[$column]) && !$this->holdsSensitiveValue($change, $policies)) {
                continue;
            }
            foreach ($change as $side => $value) {
                $changes[$column][$side] = RedactedValue::instance();
            }
        }

        return $changes;
    }

    /**
     * @param array{old?: mixed, new?: mixed} $change
     * @param list<ISensitiveDataPolicy> $policies
     */
    private function holdsSensitiveValue(array $change, array $policies): bool
    {
        foreach ($change as $value) {
            if ($value === null) {
                continue;
            }
            foreach ($policies as $policy) {
                if ($policy->isSensitiveValue($value)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Equality of two values read from the same column: NULL only equals NULL, scalars by their text
     * (a driver may give 5 or '5' for the same stored number).
     */
    private static function sameStoredValue(mixed $a, mixed $b): bool
    {
        // null is not scalar: NULL only equals NULL by the identity below
        return is_scalar($a) && is_scalar($b) ? (string) $a === (string) $b : $a === $b;
    }

    /** SELECT of the tracked columns (identifier and every written column, the soft delete mark included). */
    private function snapshotSelect(): string
    {
        return 'SELECT ' . implode(', ', array_map(fn(ColumnMapping $c): string => $this->quote($c->column), $this->trackedColumns))
            . ' FROM ' . $this->tableSql;
    }

    /**
     * @param array<string, array{id: mixed, row: array<string, mixed>}> $into
     */
    private function collectSnapshot(PDOStatement $statement, array &$into): void
    {
        try {
            while (($fetched = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $row = [];
                foreach ($this->trackedColumns as $i => $column) {
                    $value = $fetched[$i] ?? null;
                    if (is_resource($value)) {
                        $value = (string) stream_get_contents($value);
                    }
                    $row[$column->column] = $value;
                }
                $id = $this->converter->toDatabase($this->idColumn, $this->converter->fromDatabase($this->idColumn, $row[$this->idColumn->column]));
                $into[(string) $id] = ['id' => $id, 'row' => $row];
            }
        } finally {
            $statement->closeCursor();
        }
    }

    /** The instant of a change record: the repository's clock, not truncated. */
    private function auditInstant(): DateTimeImmutable
    {
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now');
        if (!$now instanceof DateTimeInterface) {
            throw new RuntimeException(sprintf('The clock of the repository returned %s instead of a DateTimeInterface.', get_debug_type($now)));
        }

        return DateTimeImmutable::createFromInterface($now);
    }

    abstract private function whereSql(SqlWhereClause $where): string;

    abstract private function quote(string $identifier): string;

    abstract private function run(string $sql, array $params = []): PDOStatement;
}
