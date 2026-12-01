<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IDocumentRequirementStore;
use Antevemus\ASpecification\Contracts\Sql\ISqlPagination;
use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use Antevemus\ASpecification\Persistence\ITransactionManager;
use Antevemus\ASpecification\Persistence\PdoTransactionManager;
use Antevemus\ASpecification\Sql\Dialects\SqlDialectFactory;
use Antevemus\ASpecification\Sql\SqlDialect;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * PdoDocumentRequirementStore - The Document Matrix and Its History in Relational Tables over PDO
 *
 * The relational IDocumentRequirementStore (2.17.0, forward 067, D1), in the shape of PdoRuleCatalogStore: writes the
 * tables `document_requirement_group` and `document_requirement` that PdoRuleCatalog::findDocumentRules() reads, and
 * the history `document_requirement_change`, all of the reference DDL `resources/sql/rule_catalog.ansi.sql` once the
 * additive migration 2.17.0 of its header has run (D5, D8: the column `version` of both tables and the history table).
 * Same contract as InMemoryDocumentRequirementStore.
 *
 * Existing tables are read where they are, in the conventions of PdoRuleCatalog:
 * - `$schema` and `$tables` (roles `group`, `requirement` and `change`): plain SQL identifiers
 * - `$columns`: canonical column => real column, ONE map for both tables of the matrix, as in PdoRuleCatalog (`id`,
 *   `code`, `scope`, `scenario`, `sort_order`, `active` of the group; `id`, `group_id`, `document_type_code`,
 *   `requirement_mode`, `alternative_set_code`, `condition_expression`, `sort_order`, `active` of the requirement) and
 *   `version` (`version` by default), the same name in both tables. forCatalog() takes the tables and the column map
 *   of a PdoRuleCatalog, so that the editor writes what the catalog reads. The history table has the columns of the
 *   reference DDL (CHANGE_COLUMNS)
 * - the description of a group (OPTIONAL_COLUMNS, D3): read into the photo and written by updateGroup() only when the
 *   map has `group_description` (the canonical name of PdoRuleCatalog::COLUMNS_SINCE_2_17, the optional column of 2.17.0, which reads
 *   the `description` column of the group table); absent by default (null = absent), and then the photo keeps a null
 *   description (supportsGroupDescription() false). forCatalog() takes it from the catalog
 * - a requirement is read with the code, the scope and the scenario of its group (an INNER JOIN on `group_id`): one
 *   whose group is gone is not read; its key is the code of the group, the document type and the alternative set
 *   (`IS NULL` when it has none). A NULL alternative set is not unique in most databases: two rows with the same key
 *   are refused (RuleCatalogStoreException), never written
 *
 * SQL: portable and parameterized; every identifier validated against `[A-Za-z_][A-Za-z0-9_]*`, every value bound,
 * named placeholders used once each. A change is a compare-and-set of the version (`UPDATE ... SET ..., version =
 * version + 1 WHERE code = :code AND version = :expected_version` for a group, `WHERE id = :id AND ...` for a
 * requirement, whose id is read by its key first: one row or nothing). A history row is written by INSERT, a key
 * violation answered as "already there" when the row is there now; on PostgreSQL inside a transaction such an INSERT,
 * and the probes of assertReady(), run under a savepoint (the approach of PdoRuleCatalogStore). On SQLite, a write that meets another connection's write (SQLITE_BUSY) is
 * the lost race: the compare-and-set answers false. Instants are written in UTC as `Y-m-d H:i:s.u`
 * (PdoRuleCatalogStore::instantText()). The error mode of the connection is left untouched.
 *
 * Failures are RuleCatalogStoreException with the operation and the SQLSTATE; the driver message, which may quote
 * the values of the row, stays in the previous exception.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class PdoDocumentRequirementStore implements IDocumentRequirementStore
{
    /** Default table names by role, mirroring the reference DDL. */
    public const DEFAULT_TABLES = [
        'group' => 'document_requirement_group',
        'requirement' => 'document_requirement',
        'change' => 'document_requirement_change',
    ];

    /** Canonical columns of the two tables of the matrix that the store maps (PdoRuleCatalog's, plus `version`). */
    public const COLUMNS = [
        'id', 'code', 'scope', 'scenario', 'sort_order', 'active', 'group_id', 'document_type_code', 'requirement_mode',
        'alternative_set_code', 'condition_expression', 'version',
    ];

    /**
     * Optional canonical columns, absent unless mapped: the description of a group, under the canonical name that
     * PdoRuleCatalog gives it (`group_description`, COLUMNS_SINCE_2_17 maps it to `description`).
     */
    public const OPTIONAL_COLUMNS = ['group_description'];

    /** Columns of the history table (reference DDL, 2.17.0). */
    public const CHANGE_COLUMNS = [
        'change_id', 'entity_kind', 'entity_key', 'version', 'change_kind', 'snapshot', 'snapshot_hash',
        'changed_fields', 'reason', 'origin', 'changed_at', 'changed_by',
    ];

    /** Columns of the group a compare-and-set may write. */
    private const GROUP_WRITABLE = ['active', 'description', 'scenario', 'scope', 'sort_order'];

    /** Columns of the requirement a compare-and-set may write. */
    private const REQUIREMENT_WRITABLE = ['active', 'condition_expression', 'requirement_mode', 'sort_order'];

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    private const SAVEPOINT = 'aspec_document_matrix';

    /** SQLite result code of a busy (locked) database, as PDO reports it (errorInfo[1]). */
    private const SQLITE_BUSY = 5;

    /** @var array{group: string, requirement: string, change: string} Schema-qualified table names */
    private readonly array $tables;

    /** @var array<string, string> Canonical column => real column */
    private readonly array $columns;

    private readonly ITransactionManager $transactions;

    private readonly ?ISqlPagination $pagination;

    private readonly string $driver;

    private bool $ready = false;

    /**
     * @param PDO $pdo Connection to the database holding the matrix (its error mode is left untouched)
     * @param string $schema Optional schema (or database) qualifying the three tables; '' = unqualified
     * @param array<string, string> $tables Table names by role (`group`, `requirement`, `change`); missing roles keep
     *                                      the default
     * @param array<string, string|null> $columns Real column by canonical column (COLUMNS and OPTIONAL_COLUMNS); missing
     *                                            ones keep the canonical name; `group_description` is absent unless
     *                                            mapped (null = absent)
     * @param ITransactionManager|null $transactions Unit of work (null = a PdoTransactionManager on $pdo)
     * @throws InvalidArgumentException When a name is not a plain SQL identifier, or a role or a column is unknown
     */
    public function __construct(
        private readonly PDO $pdo,
        string $schema = '',
        array $tables = self::DEFAULT_TABLES,
        array $columns = [],
        ?ITransactionManager $transactions = null
    ) {
        if ($schema !== '' && preg_match(self::IDENTIFIER, $schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Document matrix schema "%s" is not a plain SQL identifier.', $schema));
        }
        foreach (array_keys($tables) as $role) {
            if (!array_key_exists($role, self::DEFAULT_TABLES)) {
                throw new InvalidArgumentException(sprintf('Unknown document matrix store table role "%s". Expected: group, requirement, change.', (string) $role));
            }
        }
        $resolved = [];
        foreach (self::DEFAULT_TABLES as $role => $default) {
            $name = $tables[$role] ?? $default;
            if (!is_string($name) || preg_match(self::IDENTIFIER, $name) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Document matrix table "%s" (role %s) is not a plain SQL identifier.',
                    is_string($name) ? $name : get_debug_type($name),
                    $role
                ));
            }
            $resolved[$role] = $schema !== '' ? $schema . '.' . $name : $name;
        }
        /** @var array{group: string, requirement: string, change: string} $resolved */
        $this->tables = $resolved;
        $this->columns = self::resolveColumns($columns);

        $this->transactions = $transactions ?? new PdoTransactionManager($pdo);
        $this->driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $dialect = SqlDialectFactory::create(SqlDialect::fromDriver($this->driver));
        $this->pagination = $dialect instanceof ISqlPagination ? $dialect : null;
    }

    /**
     * The store over the tables and the column map of a catalog, with the history table beside them (in the schema of
     * the group table): the editor writes exactly what PdoRuleCatalog::findDocumentRules() reads. The `version` of the
     * map is taken when the catalog maps it (one map for every table, as in PdoRuleCatalog); otherwise the default
     * column name.
     *
     * @param PDO $pdo The connection of the catalog
     * @param PdoRuleCatalog $catalog The catalog whose matrix the editor writes
     * @param string $changeTable Name of the history table (unqualified)
     * @param ITransactionManager|null $transactions Unit of work (null = a PdoTransactionManager on $pdo)
     * @throws InvalidArgumentException When a name is not a plain SQL identifier, or the two tables of the matrix are
     *                                  in different schemas
     */
    public static function forCatalog(PDO $pdo, PdoRuleCatalog $catalog, string $changeTable = 'document_requirement_change', ?ITransactionManager $transactions = null): self
    {
        $split = static function (string $qualified): array {
            $parts = explode('.', $qualified);
            $table = array_pop($parts);

            return [implode('.', $parts), $table];
        };
        [$schema, $group] = $split($catalog->getTables()['group']);
        [$requirementSchema, $requirement] = $split($catalog->getTables()['requirement']);
        if ($requirementSchema !== $schema) {
            throw new InvalidArgumentException('The two tables of the document matrix of the catalog are in different schemas: build the store with its constructor.');
        }

        return new self(
            $pdo,
            $schema,
            ['group' => $group, 'requirement' => $requirement, 'change' => $changeTable],
            array_intersect_key($catalog->getColumns(), array_flip([...self::COLUMNS, ...self::OPTIONAL_COLUMNS])),
            $transactions
        );
    }

    /**
     * Schema-qualified table names in use, by role.
     *
     * @return array{group: string, requirement: string, change: string}
     */
    public function getTables(): array
    {
        return $this->tables;
    }

    /**
     * Real column of every canonical column of the two tables of the matrix.
     *
     * @return array<string, string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** The connection. */
    public function getPdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * {@inheritdoc}
     *
     * Three probes that read nothing (`WHERE 1 = 0`): the version column of each table of the matrix and every column
     * of the history table, plus the description of the group when it is mapped. Once they answer, the store does not
     * probe again.
     */
    public function assertReady(): void
    {
        if ($this->ready) {
            return;
        }
        $migration = 'run the additive migration 2.17.0 (forward 067) of the header of resources/sql/rule_catalog.ansi.sql';
        foreach (['group' => 'group', 'requirement' => 'requirement'] as $role => $what) {
            if (!$this->probe(sprintf('SELECT %s FROM %s WHERE 1 = 0', $this->columns['version'], $this->tables[$role]))) {
                throw new RuleCatalogStoreException(sprintf(
                    'The document requirement %s table %s has no column %s (the version of a row), which the audited path needs: %s.',
                    $what,
                    $this->tables[$role],
                    $this->columns['version'],
                    $migration
                ));
            }
        }
        if (isset($this->columns['group_description']) && !$this->probe(sprintf('SELECT %s FROM %s WHERE 1 = 0', $this->columns['group_description'], $this->tables['group']))) {
            throw new RuleCatalogStoreException(sprintf(
                'The document requirement group table %s has no column %s (the description of a group, mapped as group_description): run the additive migration 2.17.0 of the description of a group (ALTER TABLE document_requirement_group ADD COLUMN description) of the header of resources/sql/rule_catalog.ansi.sql, or leave the column unmapped.',
                $this->tables['group'],
                $this->columns['group_description']
            ));
        }
        if (!$this->probe(sprintf('SELECT %s FROM %s WHERE 1 = 0', implode(', ', self::CHANGE_COLUMNS), $this->tables['change']))) {
            throw new RuleCatalogStoreException(sprintf(
                'The history table %s of the document matrix is missing or lacks one of its columns (%s): %s.',
                $this->tables['change'],
                implode(', ', self::CHANGE_COLUMNS),
                $migration
            ));
        }
        $this->ready = true;
    }

    /** {@inheritdoc} */
    public function supportsGroupDescription(): bool
    {
        return isset($this->columns['group_description']);
    }

    /** {@inheritdoc} */
    public function findGroup(string $code): ?array
    {
        $rows = $this->fetchAll(
            sprintf('SELECT %s FROM %s WHERE %s = :code', $this->groupSelectList(), $this->tables['group'], $this->columns['code']),
            [':code' => $code],
            'read the group',
            $code
        );

        return $rows === [] ? null : DocumentRequirementSnapshot::fromStoredGroup($rows[0]);
    }

    /** {@inheritdoc} */
    public function findGroups(): array
    {
        $rows = array_map(
            DocumentRequirementSnapshot::fromStoredGroup(...),
            $this->fetchAll(sprintf('SELECT %s FROM %s', $this->groupSelectList(), $this->tables['group']), [], 'read the groups', null)
        );
        // In PHP, not in SQL: the order of strcmp, whatever the collation of the database
        usort($rows, static fn(array $a, array $b): int => strcmp($a['code'], $b['code']));

        return $rows;
    }

    /** {@inheritdoc} */
    public function findRequirement(DocumentRequirementKey $key): ?array
    {
        $text = $key->toString();
        [$where, $params] = $this->keyPredicate($key);
        $rows = $this->fetchAll(
            sprintf('SELECT %s FROM %s WHERE %s', $this->requirementSelectList(), $this->joinedTables(), $where),
            $params,
            'read the requirement',
            $text
        );
        if (count($rows) > 1) {
            throw $this->ambiguous($key);
        }

        return $rows === [] ? null : DocumentRequirementSnapshot::fromStoredRequirement($rows[0]);
    }

    /** {@inheritdoc} */
    public function findRequirements(): array
    {
        $rows = [];
        foreach ($this->fetchAll(sprintf('SELECT %s FROM %s', $this->requirementSelectList(), $this->joinedTables()), [], 'read the requirements', null) as $stored) {
            $row = DocumentRequirementSnapshot::fromStoredRequirement($stored);
            $key = DocumentRequirementKey::ofRow($row);
            $text = $key->toString();
            if (isset($rows[$text])) {
                throw $this->ambiguous($key);
            }
            $rows[$text] = $row;
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    /** {@inheritdoc} */
    public function compareAndSetGroup(string $code, int $expectedVersion, array $changes): bool
    {
        return $this->compareAndSet('group', 'code', $code, $expectedVersion, array_intersect_key($changes, array_flip(self::GROUP_WRITABLE)), $code);
    }

    /** {@inheritdoc} */
    public function compareAndSetRequirement(DocumentRequirementKey $key, int $expectedVersion, array $changes): bool
    {
        $text = $key->toString();
        [$where, $params] = $this->keyPredicate($key);
        $ids = $this->fetchAll(sprintf('SELECT t.%s AS id FROM %s WHERE %s', $this->columns['id'], $this->joinedTables(), $where), $params, 'read the requirement', $text);
        if (count($ids) > 1) {
            throw $this->ambiguous($key);
        }
        if ($ids === []) {
            return false;
        }

        return $this->compareAndSet('requirement', 'id', $ids[0]['id'], $expectedVersion, array_intersect_key($changes, array_flip(self::REQUIREMENT_WRITABLE)), $text);
    }

    /** {@inheritdoc} */
    public function appendRevision(DocumentRequirementRevision $revision): bool
    {
        $values = [
            'change_id' => $revision->changeId,
            'entity_kind' => $revision->entity->value,
            'entity_key' => $revision->entityKey,
            'version' => $revision->version,
            'change_kind' => $revision->kind->value,
            'snapshot' => $revision->snapshot,
            'snapshot_hash' => $revision->snapshotHash,
            'changed_fields' => $revision->changedFields === [] ? null : implode(',', $revision->changedFields),
            'reason' => $revision->reason,
            'origin' => $revision->origin,
            'changed_at' => PdoRuleCatalogStore::instantText($revision->changedAt),
            'changed_by' => $revision->changedBy,
        ];
        $params = [];
        foreach ($values as $column => $value) {
            $params[':v_' . $column] = $value;
        }

        return $this->insertUnlessRaced(
            sprintf('INSERT INTO %s (%s) VALUES (%s)', $this->tables['change'], implode(', ', array_keys($values)), implode(', ', array_keys($params))),
            $params,
            fn(): bool => $this->exists(
                sprintf('SELECT entity_key FROM %s WHERE entity_kind = :entity_kind AND entity_key = :entity_key AND version = :version', $this->tables['change']),
                [':entity_kind' => $revision->entity->value, ':entity_key' => $revision->entityKey, ':version' => $revision->version]
            ),
            'append to the history of the document matrix',
            $revision->entityKey
        );
    }

    /** {@inheritdoc} */
    public function findRevision(DocumentRequirementEntity $entity, string $entityKey, int $version): ?DocumentRequirementRevision
    {
        $rows = $this->fetchAll(
            sprintf('SELECT %s FROM %s WHERE entity_kind = :entity_kind AND entity_key = :entity_key AND version = :version', implode(', ', self::CHANGE_COLUMNS), $this->tables['change']),
            [':entity_kind' => $entity->value, ':entity_key' => $entityKey, ':version' => $version],
            'read the history of the document matrix',
            $entityKey
        );

        return $rows === [] ? null : $this->hydrateRevision($rows[0]);
    }

    /**
     * {@inheritdoc}
     *
     * One query: the rows whose version is the largest of their entity and key (a correlated subquery, portable).
     */
    public function lastRevisions(DocumentRequirementEntity $entity, ?string $entityKey = null): array
    {
        $params = [':entity_kind' => $entity->value];
        $sql = sprintf(
            'SELECT %s FROM %s h WHERE h.entity_kind = :entity_kind AND h.version = (SELECT MAX(m.version) FROM %s m WHERE m.entity_kind = h.entity_kind AND m.entity_key = h.entity_key)',
            implode(', ', self::CHANGE_COLUMNS),
            $this->tables['change'],
            $this->tables['change']
        );
        if ($entityKey !== null) {
            $sql .= ' AND h.entity_key = :entity_key';
            $params[':entity_key'] = $entityKey;
        }
        $last = [];
        foreach ($this->fetchAll($sql, $params, 'read the history of the document matrix', $entityKey) as $row) {
            $revision = $this->hydrateRevision($row);
            $last[$revision->entityKey] = $revision;
        }
        ksort($last, SORT_STRING);

        return $last;
    }

    /** {@inheritdoc} */
    public function history(?DocumentRequirementEntity $entity = null, ?string $entityKey = null, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException(sprintf('The history limit must be at least 1, %d given.', $limit));
        }
        $params = [];
        $where = [];
        if ($entity !== null) {
            $where[] = 'entity_kind = :entity_kind';
            $params[':entity_kind'] = $entity->value;
            if ($entityKey !== null) {
                $where[] = 'entity_key = :entity_key';
                $params[':entity_key'] = $entityKey;
            }
        }
        $sql = sprintf(
            'SELECT %s FROM %s%s ORDER BY changed_at DESC, change_id DESC',
            implode(', ', self::CHANGE_COLUMNS),
            $this->tables['change'],
            $where === [] ? '' : ' WHERE ' . implode(' AND ', $where)
        );
        if ($this->pagination !== null) {
            $sql = $this->pagination->paginate($sql, $limit);
        }

        return array_map($this->hydrateRevision(...), array_slice($this->fetchAll($sql, $params, 'read the history of the document matrix', null), 0, $limit));
    }

    /** {@inheritdoc} */
    public function getTransactionManager(): ITransactionManager
    {
        return $this->transactions;
    }

    /**
     * @param array<string, mixed> $columns
     * @return array<string, string>
     */
    private static function resolveColumns(array $columns): array
    {
        $map = array_combine(self::COLUMNS, self::COLUMNS);
        foreach ($columns as $canonical => $real) {
            $optional = in_array($canonical, self::OPTIONAL_COLUMNS, true);
            if (!is_string($canonical) || (!$optional && !in_array($canonical, self::COLUMNS, true))) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown document matrix store column "%s". Expected one of: %s.',
                    (string) $canonical,
                    implode(', ', [...self::COLUMNS, ...self::OPTIONAL_COLUMNS])
                ));
            }
            if ($optional && $real === null) {
                unset($map[$canonical]);
                continue;
            }
            if (!is_string($real) || preg_match(self::IDENTIFIER, $real) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Document matrix store column "%s" (canonical %s) is not a plain SQL identifier.',
                    is_string($real) ? $real : get_debug_type($real),
                    $canonical
                ));
            }
            $map[$canonical] = $real;
        }

        return $map;
    }

    /** Select list of the group table: its columns under their canonical alias, the description when mapped. */
    private function groupSelectList(): string
    {
        $select = [];
        foreach (['code', 'scope', 'scenario', 'sort_order', 'active', 'version'] as $canonical) {
            $real = $this->columns[$canonical];
            $select[] = $real === $canonical ? $real : $real . ' AS ' . $canonical;
        }
        if (isset($this->columns['group_description'])) {
            $select[] = $this->columns['group_description'] . ' AS description';
        }

        return implode(', ', $select);
    }

    /** Select list of a requirement with its group (aliases `g` and `t`, as PdoRuleCatalog::findDocumentRules()). */
    private function requirementSelectList(): string
    {
        $select = ['g.' . $this->columns['code'] . ' AS group_code', 'g.' . $this->columns['scope'] . ' AS scope', 'g.' . $this->columns['scenario'] . ' AS scenario'];
        foreach (['document_type_code', 'requirement_mode', 'alternative_set_code', 'condition_expression', 'sort_order', 'active', 'version'] as $canonical) {
            $select[] = 't.' . $this->columns[$canonical] . ' AS ' . $canonical;
        }

        return implode(', ', $select);
    }

    /** The two tables of the matrix, joined as PdoRuleCatalog::findDocumentRules() joins them. */
    private function joinedTables(): string
    {
        return sprintf('%s g INNER JOIN %s t ON t.%s = g.%s', $this->tables['group'], $this->tables['requirement'], $this->columns['group_id'], $this->columns['id']);
    }

    /**
     * The predicate of the key of a requirement, with its parameters.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function keyPredicate(DocumentRequirementKey $key): array
    {
        $params = [':group_code' => $key->groupCode, ':document_type_code' => $key->documentTypeCode];
        $set = 't.' . $this->columns['alternative_set_code'];
        if ($key->alternativeSetCode === null) {
            $setPredicate = $set . ' IS NULL';
        } else {
            $setPredicate = $set . ' = :alternative_set_code';
            $params[':alternative_set_code'] = $key->alternativeSetCode;
        }

        return [
            sprintf('g.%s = :group_code AND t.%s = :document_type_code AND %s', $this->columns['code'], $this->columns['document_type_code'], $setPredicate),
            $params,
        ];
    }

    /**
     * The compare-and-set of one row: the group by its code, the requirement by its id.
     *
     * @param string $by Canonical column that finds the row (`code` or `id`)
     * @param array<string, mixed> $changes Canonical values of the columns to write
     */
    private function compareAndSet(string $role, string $by, mixed $identity, int $expectedVersion, array $changes, string $key): bool
    {
        $set = [];
        $params = [];
        foreach ($changes as $canonical => $value) {
            // the description of a group lives under its optional canonical name
            $column = $canonical === 'description' ? ($this->columns['group_description'] ?? null) : $this->columns[$canonical];
            if ($column === null) {
                if ($value === null) {
                    continue;
                }
                throw new RuleCatalogStoreException(sprintf('This document matrix store does not map the description of a group (group_description): it cannot write it for group %s.', $key), $key);
            }
            $set[] = $column . ' = :v_' . $canonical;
            $params[':v_' . $canonical] = $canonical === 'active' ? ($value ? 'Y' : 'N') : $value;
        }
        $set[] = sprintf('%1$s = %1$s + 1', $this->columns['version']);
        $params[':' . $by] = $identity;
        $params[':expected_version'] = $expectedVersion;
        $sql = sprintf(
            'UPDATE %s SET %s WHERE %s = :%s AND %s = :expected_version',
            $this->tables[$role],
            implode(', ', $set),
            $this->columns[$by],
            $by,
            $this->columns['version']
        );
        try {
            $statement = $this->prepareAndExecute($sql, $params);
        } catch (PDOException $e) {
            if ($this->isSqliteBusy($e)) {
                return false;
            }
            throw $this->wrap($e, 'change the ' . $role, $key);
        }

        return $statement->rowCount() === 1;
    }

    private function ambiguous(DocumentRequirementKey $key): RuleCatalogStoreException
    {
        return new RuleCatalogStoreException(
            sprintf('%s is not unique: more than one row of %s has its key (a NULL alternative_set_code is not unique in most databases); remove the duplicate.', $key->label(), $this->tables['requirement']),
            $key->toString()
        );
    }

    /**
     * @param array<string, mixed> $row
     * @throws RuleCatalogStoreException When a value cannot be read
     */
    private function hydrateRevision(array $row): DocumentRequirementRevision
    {
        $key = (string) $row['entity_key'];
        $entity = DocumentRequirementEntity::tryFrom((string) $row['entity_kind'])
            ?? throw new RuleCatalogStoreException('A history row of the document matrix has an unknown entity_kind.', $key);
        $kind = RuleChangeKind::tryFrom((string) $row['change_kind'])
            ?? throw new RuleCatalogStoreException('A history row of the document matrix has an unknown change_kind.', $key);
        try {
            $at = new DateTimeImmutable((string) $row['changed_at'], new DateTimeZone('UTC'));
        } catch (Exception $e) {
            throw new RuleCatalogStoreException('A history row of the document matrix has a changed_at that is not an instant.', $key, $e);
        }
        $fields = (string) ($row['changed_fields'] ?? '');
        $snapshot = $row['snapshot'];

        return new DocumentRequirementRevision(
            $entity,
            $key,
            (int) $row['version'],
            $kind,
            is_resource($snapshot) ? (string) stream_get_contents($snapshot) : (string) $snapshot,
            (string) $row['snapshot_hash'],
            $fields === '' ? [] : explode(',', $fields),
            (string) $row['reason'],
            (string) $row['origin'],
            $at,
            $row['changed_by'] === null ? null : (string) $row['changed_by'],
            $row['change_id'] === null ? null : (string) $row['change_id']
        );
    }

    /**
     * Runs an INSERT that another writer may have raced: when the key rejects it and $exists confirms the row is
     * there now, returns false; any other failure is thrown. On PostgreSQL inside a transaction it runs under a
     * savepoint, so that a rejected INSERT leaves the transaction usable.
     *
     * @param array<string, mixed> $params
     * @param Closure(): bool $exists
     */
    private function insertUnlessRaced(string $sql, array $params, Closure $exists, string $operation, string $key): bool
    {
        $savepoint = $this->driver === 'pgsql' && $this->pdo->inTransaction();
        if ($savepoint) {
            $this->execute('SAVEPOINT ' . self::SAVEPOINT, [], $operation, $key);
        }
        try {
            $this->execute($sql, $params, $operation, $key);
        } catch (RuleCatalogStoreException $e) {
            if ($savepoint) {
                $this->execute('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT, [], $operation, $key);
            }
            if ($e->isIntegrityViolation() && $exists()) {
                return false;
            }
            throw $e;
        }
        if ($savepoint) {
            $this->execute('RELEASE SAVEPOINT ' . self::SAVEPOINT, [], $operation, $key);
        }

        return true;
    }

    /**
     * True when the query finds a row; inside a transaction on MySQL/MariaDB the read locks (`FOR UPDATE`), so that it
     * sees a row another writer committed after the snapshot of the transaction.
     *
     * @param array<string, mixed> $params
     */
    private function exists(string $sql, array $params): bool
    {
        if ($this->driver === 'mysql' && $this->pdo->inTransaction()) {
            $sql .= ' FOR UPDATE';
        }

        return $this->fetchAll($sql, $params, 'check the row', null) !== [];
    }

    /** True when the statement runs; false when it fails (under a savepoint on PostgreSQL inside a transaction). */
    private function probe(string $sql): bool
    {
        $savepoint = $this->driver === 'pgsql' && $this->pdo->inTransaction();
        if ($savepoint) {
            $this->pdo->exec('SAVEPOINT ' . self::SAVEPOINT);
        }
        try {
            $this->prepareAndExecute($sql, [])->closeCursor();
        } catch (PDOException) {
            if ($savepoint) {
                $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . self::SAVEPOINT);
            }

            return false;
        }
        if ($savepoint) {
            $this->pdo->exec('RELEASE SAVEPOINT ' . self::SAVEPOINT);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $params
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $params, string $operation, ?string $key): array
    {
        $statement = $this->execute($sql, $params, $operation, $key);
        try {
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw $this->wrap($e, $operation, $key);
        }
        $statement->closeCursor();

        return array_map(static fn(array $row): array => array_change_key_case($row, CASE_LOWER), $rows);
    }

    /**
     * @param array<string, mixed> $params
     * @throws RuleCatalogStoreException
     */
    private function execute(string $sql, array $params, string $operation, ?string $key): PDOStatement
    {
        try {
            return $this->prepareAndExecute($sql, $params);
        } catch (PDOException $e) {
            throw $this->wrap($e, $operation, $key);
        }
    }

    /**
     * Prepares, binds and executes one statement; a failure reported without an exception (silent error mode) becomes
     * a PDOException with the errorInfo of the driver.
     *
     * @param array<string, mixed> $params
     * @throws PDOException
     */
    private function prepareAndExecute(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if (!$statement instanceof PDOStatement) {
            throw self::driverError($this->pdo->errorInfo());
        }
        // Every value bound as text, as PdoRuleCatalogStore does (measured there on SQLite, PostgreSQL 17, MySQL 8.4
        // and MariaDB 11.4): a NULL stays NULL, an integer is converted by the database
        foreach ($params as $name => $value) {
            $statement->bindValue($name, $value);
        }
        if (!$statement->execute()) {
            throw self::driverError($statement->errorInfo());
        }

        return $statement;
    }

    /**
     * @param array<int, mixed> $errorInfo PDO errorInfo() triple
     */
    private static function driverError(array $errorInfo): PDOException
    {
        $e = new PDOException(sprintf('[%s] %s', (string) ($errorInfo[0] ?? ''), (string) ($errorInfo[2] ?? 'unknown driver error')));
        $e->errorInfo = $errorInfo;

        return $e;
    }

    /** True when SQLite reported a busy (locked) database: another connection wrote. */
    private function isSqliteBusy(PDOException $e): bool
    {
        return $this->driver === 'sqlite' && ($e->errorInfo[1] ?? null) === self::SQLITE_BUSY;
    }

    private function wrap(PDOException $e, string $operation, ?string $key): RuleCatalogStoreException
    {
        $sqlState = $e->errorInfo[0] ?? null;

        return new RuleCatalogStoreException(
            sprintf(
                'The document matrix store could not %s%s (SQLSTATE %s); the driver error is the previous exception.',
                $operation,
                $key === null ? '' : sprintf(' %s', $key),
                $sqlState ?? 'unknown'
            ),
            $key,
            $e,
            $sqlState
        );
    }
}
