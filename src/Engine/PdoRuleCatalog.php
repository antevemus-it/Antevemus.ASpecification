<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IDocumentMatrixStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleTypeCatalog;
use Antevemus\ASpecification\Engine\Exceptions\LegacyVocabularyException;
use Antevemus\ASpecification\Engine\Exceptions\RuleEngineException;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use PDOStatement;

/**
 * PdoRuleCatalog - Relational Rule and Document Catalog over PDO
 *
 * IRuleCatalog implementation that reads the business rule catalog and the document requirement
 * matrix straight from relational tables: `business_rule`, `document_requirement_group` and
 * `document_requirement` by default (table and column names configurable). The reference DDL,
 * without schema and with only the columns read here, ships in `resources/sql/rule_catalog.ansi.sql`.
 *
 * Features:
 * - Portable ANSI SQL, parameterized, no dialect: unquoted identifiers validated against
 *   `[A-Za-z_][A-Za-z0-9_]*`, named placeholders used once each (safe under native prepares)
 * - Same contract as InMemoryRuleCatalog (equivalent by construction): SQL narrows the rows
 *   (`active = 'Y'`, scope, scenario, product/plan, optional validity date) and the final
 *   applicability pass and the ordering reuse InMemoryRuleCatalog over the hydrated rows
 * - Scope: a rule with null (or empty) `scope` is global and applies to every scope, as in memory
 * - Scenario: `scenario = :scenario OR scenario IS NULL`; a null scenario returns scope-global rows only
 * - `$filters` (RN-17 contract of IRuleCatalog): only the reserved keys are interpreted;
 *   `product_code` and `plan_code` (whitelist of filter columns) become
 *   `(col IS NULL OR col = '' OR col = :value)`, or `(col IS NULL OR col = '')` when absent;
 *   `reference_date` is evaluated by the in-memory pass on the hydrated validity dates;
 *   every other key is ignored, so validation context never leaks into SQL (the Portuguese names
 *   of the reserved keys, read as legacy up to 1.14.x, are refused since 2.0.0, exactly as in memory)
 * - Optional validity filter in SQL through withAsOf(); without it the rows arrive with their
 *   dates and the in-memory contract decides (only when `reference_date` is given)
 * - `findDocumentRules()` joins group and requirement by `group_id`; both must be active
 * - Hydration through RuleDefinition::fromArray / DocumentRuleDefinition::fromArray; the
 *   `parameters` column holds a JSON object (null or empty = no parameters)
 * - Column map (1.7.0): `$columns` maps a canonical column (the English name of the reference DDL)
 *   to the real column of the consumer table, in the spirit of the SQL visitor's FieldMapper; each
 *   real column is selected under its canonical alias, so hydration never depends on the real names.
 *   A canonical column shared by several tables (`id`, `code`, `scope`, `scenario`, `sort_order`,
 *   `condition_expression`, `active`) maps to the same real name in all of them
 * - Presets for the Portuguese schema of 1.5.0/1.6.x (`regra_negocio`, `grupo_documento_obrigatorio`,
 *   `grupo_documento_obrigatorio_tipo`): legacyPortugueseTables() and legacyPortugueseColumns() map the
 *   table and column NAMES, so those tables are read without renaming them; their action VALUES must
 *   be English since 2.0.0 (`bloquear`, `alertar`, `apenas_log` are refused; UPDATE in UPGRADE-2.0.md)
 * - No cache: a caching decorator wraps the catalog when needed
 * - findRuleByCode() (2.4.0, forward 041, D7): the active rule with a code, whatever its scope, scenario
 *   and product/plan (the validity window of withAsOf() still applies)
 * - `spec_json` (2.4.0, forward 041, D7): the column the reference DDL gained in 2.4.0 (a rule whose body
 *   is a serialized specification, see RuleDefinition::getSpecJson()). It is absent by default, so that a
 *   table created by the DDL of 2.3.0 keeps being read untouched; a table that has it says so with
 *   `columns: PdoRuleCatalog::COLUMNS_SINCE_2_4` (or `['spec_json' => '<real column>']`, merged with any
 *   other mapping); `'spec_json' => null` keeps it absent
 * - findRulesByType() (IRuleTypeCatalog, 2.5.0, forward 048, D4): the rules of one type from every scenario
 *   in ONE query (`rule_type = :rule_type`, no scenario predicate, the same scope, product/plan and
 *   withAsOf() narrowing as findRules()), then the same final pass as InMemoryRuleCatalog, so both catalogs
 *   answer the same rules in the same order (priority descending, then code by strcmp)
 * - `version` (2.13.0, forward 060, D9): the column RuleCatalogEditor increments on every change (the additive
 *   migration 2.13.0 of the header of the reference DDL). Absent by default, as `spec_json`, so that the SQL and
 *   every answer stay those of 2.12.0 (RN-01); a table that has it says so with
 *   `columns: PdoRuleCatalog::COLUMNS_SINCE_2_13` (merged with any other mapping, e.g.
 *   `[...PdoRuleCatalog::COLUMNS_SINCE_2_4, ...PdoRuleCatalog::COLUMNS_SINCE_2_13]`), and every rule read carries it
 *   (RuleDefinition::getVersion()); the engine then stamps it on the failures of the rule (`rule_version`). The
 *   message that refuses an unknown column keeps listing the columns of 2.12.0
 * - findRulesByTypeWithInactive() (IRuleStateCatalog, 2.17.0, forward 066, D1): the rules of one type, active and
 *   inactive, in ONE query: the predicates of findRulesByType() without `active = 'Y'`, the validity window of
 *   withAsOf() applied to the inactive rows only (`active = 'Y' OR (window)`), `active` read in the row (a rule is
 *   active when its column is `'Y'`, the criterion of the active reads); the hydrated rows go through
 *   InMemoryRuleCatalog::findRulesByTypeWithInactive() (reference_date on the inactive ones, exact product/plan,
 *   order), so both catalogs answer alike by construction. RulePrecedence::findRuleState() reads it
 * - `group_description` (2.17.0, forward 066, D5): the description of a document requirement group, the label of a
 *   pending document (the additive migration 2.17.0 of the header of the reference DDL). Absent by default, so that
 *   the SQL of findDocumentRules() stays that of 2.16.0; a table that has it says so with
 *   `columns: PdoRuleCatalog::COLUMNS_SINCE_2_17` (merged with any other mapping), and every requirement read
 *   carries it (DocumentRuleDefinition::getGroupDescription()). The message that refuses an unknown column keeps
 *   listing the columns of 2.12.0
 * - findDocumentMatrixState() (IDocumentMatrixStateCatalog, 2.18.0, forward 068, D2): the matrix of a scope and a
 *   scenario with what was switched off, in ONE query: the groups of findDocumentRules() without `active = 'Y'`, LEFT
 *   JOINed to their requirements (a group without requirements comes as one row), the switch of the group and of the
 *   requirement decided by the database (`CASE WHEN active = 'Y' THEN 1 ELSE 0 END`, the comparison of the WHERE of
 *   findDocumentRules()), in its order; the rows go through InMemoryRuleCatalog::findDocumentMatrixState(), so `rules`
 *   is what findDocumentRules() answers by construction. The SQL of findDocumentRules() does not change
 *
 * Applicability lives in the columns `product_code`, `plan_code`, `valid_from`, `valid_until`: entries
 * under those four keys (or their Portuguese names of 1.6.x) inside the `parameters` JSON are dropped on
 * hydration, as they always were, so that the SQL narrowing and the in-memory contract always read the
 * same values (they never restricted anything in this catalog, in either language).
 * Date columns must come back as ISO dates (`YYYY-MM-DD`), which is the default of every PDO driver
 * except Oracle (set `NLS_DATE_FORMAT` there).
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class PdoRuleCatalog implements IRuleCatalog, IRuleTypeCatalog, IRuleStateCatalog, IDocumentMatrixStateCatalog
{
    /** Default table names by role, mirroring the reference DDL. */
    public const DEFAULT_TABLES = [
        'rule' => 'business_rule',
        'group' => 'document_requirement_group',
        'requirement' => 'document_requirement',
    ];

    /**
     * Portuguese role names of 1.5.0/1.6.x (legacy => canonical), accepted as keys of `$tables` up to
     * 1.14.x; refused since 2.0.0 (LegacyVocabularyException): use `rule`, `group`, `requirement`.
     */
    public const LEGACY_TABLE_ROLES = [
        'regra' => 'rule',
        'grupo' => 'group',
        'grupo_tipo' => 'requirement',
    ];

    /** Canonical columns read from the rule table (the keys RuleDefinition::fromArray understands). */
    public const RULE_COLUMNS = [
        'code', 'name', 'description', 'rule_type', 'violation_action',
        'int_value', 'decimal_value', 'text_value', 'legal_basis', 'violation_message',
        'condition_expression', 'priority', 'scope', 'scenario', 'parameters', 'active',
        'product_code', 'plan_code', 'valid_from', 'valid_until',
    ];

    /** Canonical columns of the rule table added to the reference DDL in 2.4.0 (absent by default). */
    public const RULE_COLUMNS_SINCE_2_4 = ['spec_json'];

    /**
     * Column map of a rule table created (or migrated) by the reference DDL of 2.4.0: the serialized
     * specification of a rule. Pass it as `$columns` (merged with any other mapping).
     */
    public const COLUMNS_SINCE_2_4 = ['spec_json' => 'spec_json'];

    /** Canonical columns of the rule table added by the migration 2.13.0 of the reference DDL (absent by default). */
    public const RULE_COLUMNS_SINCE_2_13 = ['version'];

    /**
     * Column map of a rule table migrated to 2.13.0 (forward 060, D9): the version of a rule, written by
     * RuleCatalogEditor. Pass it as `$columns` (merged with any other mapping).
     */
    public const COLUMNS_SINCE_2_13 = ['version' => 'version'];

    /** Canonical columns read from the document requirement group table. */
    public const GROUP_COLUMNS = ['id', 'code', 'scope', 'scenario', 'sort_order', 'active'];

    /**
     * Canonical columns of the document requirement group table added by the migration 2.17.0 of the reference DDL
     * (absent by default): `group_description`, read from the group table under its own canonical name, because
     * `description` names the column of the rule table.
     */
    public const GROUP_COLUMNS_SINCE_2_17 = ['group_description'];

    /**
     * Column map of a group table migrated to 2.17.0 (forward 066, D5): the description of a requirement group, read
     * from its `description` column. Pass it as `$columns` (merged with any other mapping).
     */
    public const COLUMNS_SINCE_2_17 = ['group_description' => 'description'];

    /** Canonical columns read from the document requirement table. */
    public const REQUIREMENT_COLUMNS = [
        'id', 'group_id', 'document_type_code', 'requirement_mode', 'alternative_set_code',
        'condition_expression', 'sort_order', 'active',
    ];

    /** Whitelist of `$filters` keys translated into SQL predicates (RN-17 reserved keys bound to a column). */
    public const FILTER_COLUMNS = [InMemoryRuleCatalog::FILTER_PRODUCT, InMemoryRuleCatalog::FILTER_PLAN];

    private const IDENTIFIER = '/^[A-Za-z_][A-Za-z0-9_]*$/';

    /** @var array{rule: string, group: string, requirement: string} Schema-qualified table names */
    private readonly array $tables;

    /** @var array<string, string> Canonical column => real column, for every canonical column */
    private readonly array $columns;

    private ?DateTimeInterface $asOf = null;

    /**
     * @param PDO $pdo Connection to the database holding the catalog (its error mode is left untouched)
     * @param string $schema Optional schema (or database) qualifying every table; '' = unqualified
     * @param array<string, string> $tables Table names by role (`rule`, `group`, `requirement`); missing
     *                                      roles keep the default
     * @param array<string, string|null> $columns Real column names by canonical column; missing columns keep
     *                                       the canonical name (see legacyPortugueseColumns()); the columns
     *                                       of RULE_COLUMNS_SINCE_2_4, RULE_COLUMNS_SINCE_2_13 and
     *                                       GROUP_COLUMNS_SINCE_2_17 are absent unless mapped (null = absent)
     * @throws InvalidArgumentException When the schema, a role, a table, a canonical column or a real
     *                                  column name is not a plain SQL identifier or is unknown
     * @throws LegacyVocabularyException When a role is one of the Portuguese roles of 1.x
     */
    public function __construct(
        private readonly PDO $pdo,
        string $schema = '',
        array $tables = self::DEFAULT_TABLES,
        array $columns = []
    ) {
        if ($schema !== '' && preg_match(self::IDENTIFIER, $schema) !== 1) {
            throw new InvalidArgumentException(sprintf('Rule catalog schema "%s" is not a plain SQL identifier.', $schema));
        }

        LegacyVocabularyException::assertNoLegacyKeys($tables, self::LEGACY_TABLE_ROLES, 'rule catalog table role');

        $byRole = [];
        foreach ($tables as $role => $name) {
            if (!array_key_exists($role, self::DEFAULT_TABLES)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown rule catalog table role "%s". Expected: %s.',
                    (string) $role,
                    implode(', ', array_keys(self::DEFAULT_TABLES))
                ));
            }
            $byRole[$role] = $name;
        }

        $resolved = [];
        foreach (self::DEFAULT_TABLES as $role => $default) {
            $name = $byRole[$role] ?? $default;
            if (!is_string($name) || preg_match(self::IDENTIFIER, $name) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Rule catalog table "%s" (role %s) is not a plain SQL identifier.',
                    is_string($name) ? $name : get_debug_type($name),
                    $role
                ));
            }
            $resolved[$role] = $schema !== '' ? $schema . '.' . $name : $name;
        }

        /** @var array{rule: string, group: string, requirement: string} $resolved */
        $this->tables = $resolved;

        $known = self::canonicalColumns();
        $map = array_combine($known, $known);
        foreach ($columns as $canonical => $real) {
            $optional = in_array($canonical, self::RULE_COLUMNS_SINCE_2_4, true)
                || in_array($canonical, self::RULE_COLUMNS_SINCE_2_13, true)
                || in_array($canonical, self::GROUP_COLUMNS_SINCE_2_17, true);
            if (!is_string($canonical) || (!$optional && !in_array($canonical, $known, true))) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown rule catalog column "%s". Expected one of: %s.',
                    (string) $canonical,
                    implode(', ', [...$known, ...self::RULE_COLUMNS_SINCE_2_4])
                ));
            }
            if ($optional && $real === null) {
                unset($map[$canonical]);
                continue;
            }
            if (!is_string($real) || preg_match(self::IDENTIFIER, $real) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Rule catalog column "%s" (canonical %s) is not a plain SQL identifier.',
                    is_string($real) ? $real : get_debug_type($real),
                    $canonical
                ));
            }
            $map[$canonical] = $real;
        }
        $this->columns = $map;
    }

    /**
     * Table names of the Portuguese schema read by 1.5.0/1.6.x, by role, for tables that predate the
     * English reference DDL: `new PdoRuleCatalog($pdo, $schema, self::legacyPortugueseTables(),
     * self::legacyPortugueseColumns())`.
     *
     * @return array{rule: string, group: string, requirement: string}
     */
    public static function legacyPortugueseTables(): array
    {
        return [
            'rule' => 'regra_negocio',
            'group' => 'grupo_documento_obrigatorio',
            'requirement' => 'grupo_documento_obrigatorio_tipo',
        ];
    }

    /**
     * Column names of the Portuguese schema read by 1.5.0/1.6.x, by canonical column (columns whose
     * name did not change, `id` and `active`, are omitted). The preset maps names only: the action
     * values stored in such tables must be English since 2.0.0 (`bloquear`, `alertar`, `apenas_log` are
     * refused with LegacyVocabularyException; UPGRADE-2.0.md has the UPDATE, constraint included).
     *
     * @return array<string, string>
     */
    public static function legacyPortugueseColumns(): array
    {
        return [
            'code' => 'codigo',
            'name' => 'nome',
            'description' => 'descricao',
            'rule_type' => 'tipo_regra',
            'violation_action' => 'acao_ao_violar',
            'int_value' => 'valor_inteiro',
            'decimal_value' => 'valor_decimal',
            'text_value' => 'valor_texto',
            'legal_basis' => 'fundamento_legal',
            'violation_message' => 'mensagem_violacao',
            'condition_expression' => 'condicional_expressao',
            'priority' => 'prioridade',
            'scope' => 'escopo',
            'scenario' => 'cenario',
            'parameters' => 'parametros',
            'product_code' => 'codigo_produto',
            'plan_code' => 'codigo_plano',
            'valid_from' => 'data_inicio_vigencia',
            'valid_until' => 'data_fim_vigencia',
            'group_id' => 'grupo_id',
            'document_type_code' => 'codigo_tipo_documento',
            'requirement_mode' => 'regra_obrigatoriedade',
            'alternative_set_code' => 'codigo_set_alternativas',
            'sort_order' => 'ordem',
        ];
    }

    /**
     * Every canonical column of the three tables, without duplicates.
     *
     * @return list<string>
     */
    public static function canonicalColumns(): array
    {
        return array_values(array_unique(array_merge(self::RULE_COLUMNS, self::GROUP_COLUMNS, self::REQUIREMENT_COLUMNS)));
    }

    /**
     * Returns a copy that filters rules by validity date in SQL: only rules with
     * `valid_from` null or `<= $asOf` and `valid_until` null or `>= $asOf`
     * (inclusive, by day) are read. The original instance is left untouched.
     *
     * @param DateTimeInterface $asOf Reference date of the validity window
     * @return static
     */
    public function withAsOf(DateTimeInterface $asOf): static
    {
        $clone = clone $this;
        $clone->asOf = $asOf;

        return $clone;
    }

    /**
     * Returns the reference date of the SQL validity filter, or null when it is not applied.
     *
     * @return DateTimeInterface|null
     */
    public function getAsOf(): ?DateTimeInterface
    {
        return $this->asOf;
    }

    /**
     * Returns the schema-qualified table names in use, by role.
     *
     * @return array{rule: string, group: string, requirement: string}
     */
    public function getTables(): array
    {
        return $this->tables;
    }

    /**
     * Returns the real column name of every canonical column (a column of RULE_COLUMNS_SINCE_2_4,
     * RULE_COLUMNS_SINCE_2_13 or GROUP_COLUMNS_SINCE_2_17 only when it is mapped).
     *
     * @return array<string, string>
     */
    public function getColumns(): array
    {
        return $this->columns;
    }

    /** {@inheritdoc} */
    public function findRules(string $scope, ?string $scenario = null, array $filters = []): array
    {
        $params = [':scope' => $scope];
        $where = $this->scopeAndApplicability($scope, $filters, $params);
        // The scenario goes right after active and scope, as up to 2.4.0 (the same SQL text)
        array_splice($where, 2, 0, [$this->scenarioPredicate($this->column('scenario'), $scenario, $params)]);

        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s ORDER BY %s DESC, %s',
            $this->ruleSelectList(),
            $this->tables['rule'],
            implode(' AND ', $where),
            $this->column('priority'),
            $this->column('code')
        );

        $rules = [];
        foreach ($this->fetchAll($sql, $params) as $row) {
            $rules[] = RuleDefinition::fromArray($this->normalizeRuleRow($row));
        }

        // Final applicability pass (RN-17: reference_date, exact product/plan match) and priority
        // ordering through the in-memory contract: both catalogs answer the same way by construction.
        return (new InMemoryRuleCatalog($rules))->findRules($scope, $scenario, $filters);
    }

    /**
     * {@inheritdoc}
     *
     * One query: the predicates of findRules() without the scenario, plus `rule_type = :rule_type`; the
     * hydrated rows go through InMemoryRuleCatalog::findRulesByType() (reference_date, exact product/plan,
     * order), so both catalogs answer alike by construction (2.5.0, forward 048, D4).
     */
    public function findRulesByType(string $scope, string $ruleType, array $filters = []): array
    {
        $params = [':scope' => $scope, ':rule_type' => $ruleType];
        $where = $this->scopeAndApplicability($scope, $filters, $params);
        $where[] = $this->column('rule_type') . ' = :rule_type';

        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s ORDER BY %s DESC, %s',
            $this->ruleSelectList(),
            $this->tables['rule'],
            implode(' AND ', $where),
            $this->column('priority'),
            $this->column('code')
        );

        $rules = [];
        foreach ($this->fetchAll($sql, $params) as $row) {
            $rules[] = RuleDefinition::fromArray($this->normalizeRuleRow($row));
        }

        return (new InMemoryRuleCatalog($rules))->findRulesByType($scope, $ruleType, $filters);
    }

    /**
     * {@inheritdoc}
     *
     * One query: the predicates of findRulesByType() without `active = 'Y'`, the validity window of withAsOf() only
     * for the inactive rows (`active = 'Y' OR (window)`); `active` is read in the row and a rule is active when it
     * is `'Y'`; the hydrated rows go through InMemoryRuleCatalog::findRulesByTypeWithInactive() (2.17.0, forward
     * 066, D1).
     */
    public function findRulesByTypeWithInactive(string $scope, string $ruleType, array $filters = []): array
    {
        $params = [':scope' => $scope, ':rule_type' => $ruleType];
        $where = $this->scopeAndApplicability($scope, $filters, $params, false);
        $where[] = $this->column('rule_type') . ' = :rule_type';
        $window = [];
        $this->addValidityWindow($window, $params);
        if ($window !== []) {
            $where[] = '(' . $this->column('active') . " = 'Y' OR (" . implode(' AND ', $window) . '))';
        }

        $sql = sprintf(
            'SELECT %s FROM %s WHERE %s ORDER BY %s DESC, %s',
            $this->ruleSelectList(),
            $this->tables['rule'],
            implode(' AND ', $where),
            $this->column('priority'),
            $this->column('code')
        );

        $rules = [];
        foreach ($this->fetchAll($sql, $params) as $row) {
            $row['active'] = is_string($row['active'] ?? null) && $row['active'] === 'Y';
            $rules[] = RuleDefinition::fromArray($this->normalizeRuleRow($row));
        }

        return (new InMemoryRuleCatalog($rules))->findRulesByTypeWithInactive($scope, $ruleType, $filters);
    }

    /**
     * Predicates shared by the rule queries (2.5.0, extracted from findRules()): active, scope (or global),
     * product and plan (a filter value narrows to the unrestricted rows and the ones restricted to it) and
     * the validity window of withAsOf(). Without `$activeOnly` (2.17.0, findRulesByTypeWithInactive()), neither
     * the active predicate nor the validity window: the caller adds the window for the inactive rows.
     *
     * @param string $scope Operational scope (bound as :scope by the caller)
     * @param array<string, mixed> $filters Validation context (reserved keys only)
     * @param array<string, string> $params Bound parameters, extended in place
     * @param bool $activeOnly The active rows within the window of withAsOf() (true), or every row (false)
     * @return list<string>
     */
    private function scopeAndApplicability(string $scope, array $filters, array &$params, bool $activeOnly = true): array
    {
        $scopeColumn = $this->column('scope');
        $where = $activeOnly ? [$this->column('active') . " = 'Y'"] : [];
        $where[] = "({$scopeColumn} = :scope OR {$scopeColumn} IS NULL OR {$scopeColumn} = '')";

        foreach (self::FILTER_COLUMNS as $key) {
            $column = $this->column($key);
            $value = InMemoryRuleCatalog::filterValue($filters, $key);
            if (is_scalar($value) && (string) $value !== '') {
                $placeholder = ':f_' . $key;
                $where[] = "({$column} IS NULL OR {$column} = '' OR {$column} = {$placeholder})";
                $params[$placeholder] = (string) $value;
            } else {
                $where[] = "({$column} IS NULL OR {$column} = '')";
            }
        }

        if ($activeOnly) {
            $this->addValidityWindow($where, $params);
        }

        return $where;
    }

    /**
     * {@inheritdoc}
     *
     * `active = 'Y' AND code = :code`, plus the validity window of withAsOf() when set (2.4.0, forward 041).
     */
    public function findRuleByCode(string $code): ?IRuleDefinition
    {
        $params = [':code' => $code];
        $where = [$this->column('active') . " = 'Y'", $this->column('code') . ' = :code'];
        $this->addValidityWindow($where, $params);

        $rows = $this->fetchAll(
            sprintf('SELECT %s FROM %s WHERE %s', $this->ruleSelectList(), $this->tables['rule'], implode(' AND ', $where)),
            $params
        );

        return $rows === [] ? null : RuleDefinition::fromArray($this->normalizeRuleRow($rows[0]));
    }

    /** {@inheritdoc} */
    public function findDocumentRules(string $scope, ?string $scenario = null): array
    {
        $params = [':scope' => $scope];
        $where = [
            'g.' . $this->column('active') . " = 'Y'",
            't.' . $this->column('active') . " = 'Y'",
            ...$this->documentReach($scenario, $params),
        ];

        $sql = sprintf(
            'SELECT %s FROM %s g INNER JOIN %s t ON t.%s = g.%s WHERE %s ORDER BY %s',
            implode(', ', $this->documentSelectList()),
            $this->tables['group'],
            $this->tables['requirement'],
            $this->column('group_id'),
            $this->column('id'),
            implode(' AND ', $where),
            $this->documentOrder()
        );

        $documentRules = [];
        foreach ($this->fetchAll($sql, $params) as $row) {
            $documentRules[] = DocumentRuleDefinition::fromArray($row);
        }

        return (new InMemoryRuleCatalog([], $documentRules))->findDocumentRules($scope, $scenario);
    }

    /**
     * {@inheritdoc}
     *
     * One query: the select list, the scope and scenario predicates and the order of findDocumentRules(), the groups LEFT
     * JOINed to their requirements and without `active = 'Y'`, plus `t.id AS requirement_id` (NULL for a group without
     * requirements) and the switches as the database compares them, `CASE WHEN g.active = 'Y' THEN 1 ELSE 0 END AS
     * group_on` and the same for `t.active` (`requirement_on`). The rows become an InMemoryRuleCatalog (each group declared
     * once, each requirement in the order of the query, switched off unless `requirement_on`), whose
     * findDocumentMatrixState() answers, so `rules` is findDocumentRules() by construction (2.18.0, forward 068, D2). A
     * group of an empty scope (only read when the scope asked is '') is refused as findDocumentRules() refuses its
     * requirements, with an InvalidArgumentException.
     */
    public function findDocumentMatrixState(string $scope, ?string $scenario = null): DocumentMatrixState
    {
        $params = [':scope' => $scope];
        $select = $this->documentSelectList();
        $select[] = 't.' . $this->column('id') . ' AS requirement_id';
        foreach (['g' => 'group_on', 't' => 'requirement_on'] as $alias => $switch) {
            $select[] = "CASE WHEN {$alias}." . $this->column('active') . " = 'Y' THEN 1 ELSE 0 END AS {$switch}";
        }

        $sql = sprintf(
            'SELECT %s FROM %s g LEFT JOIN %s t ON t.%s = g.%s WHERE %s ORDER BY %s',
            implode(', ', $select),
            $this->tables['group'],
            $this->tables['requirement'],
            $this->column('group_id'),
            $this->column('id'),
            implode(' AND ', $this->documentReach($scenario, $params)),
            $this->documentOrder()
        );

        $matrix = new InMemoryRuleCatalog();
        $declared = [];
        foreach ($this->fetchAll($sql, $params) as $row) {
            $code = (string) $row['group_code'];
            $on = static fn(string $switch): bool => (string) $row[$switch] === '1';
            if (!isset($declared[$code])) {   // one row per requirement: the group comes once per requirement
                $matrix->addDocumentGroup($code, (string) $row['scope'], $row['scenario'] === null ? null : (string) $row['scenario'], $on('group_on'));
                $declared[$code] = true;
            }
            if ($row['requirement_id'] === null) {
                continue;
            }
            $requirement = $row;
            unset($requirement['requirement_id'], $requirement['group_on'], $requirement['requirement_on']);
            if (!$on('requirement_on')) {
                $requirement['active'] = 'N';
            }
            $matrix->addDocumentRule(DocumentRuleDefinition::fromArray($requirement));
        }

        return $matrix->findDocumentMatrixState($scope, $scenario);
    }

    /**
     * The select list of the document requirements (2.18.0, extracted from findDocumentRules(), the same text): the group
     * code, scope and scenario, the requirement columns, then the description of the group when mapped.
     *
     * @return list<string>
     */
    private function documentSelectList(): array
    {
        $select = [
            'g.' . $this->column('code') . ' AS group_code',
            $this->selectColumn('g', 'scope'),
            $this->selectColumn('g', 'scenario'),
            $this->selectColumn('t', 'document_type_code'),
            $this->selectColumn('t', 'requirement_mode'),
            $this->selectColumn('t', 'alternative_set_code'),
            $this->selectColumn('t', 'condition_expression'),
            $this->selectColumn('t', 'sort_order'),
            $this->selectColumn('t', 'active'),
        ];
        if (isset($this->columns['group_description'])) {
            // 2.17.0 (forward 066, D5): the label of the group, last, so that the SQL without the mapping is that of 2.16.0
            $select[] = $this->selectColumn('g', 'group_description');
        }

        return $select;
    }

    /**
     * The scope and scenario predicates of the document requirements (2.18.0, extracted from findDocumentRules()).
     *
     * @param string|null $scenario Requested scenario; null = scope-global groups only
     * @param array<string, string> $params Bound parameters, extended in place (`:scope` is bound by the caller)
     * @return list<string>
     */
    private function documentReach(?string $scenario, array &$params): array
    {
        return [
            'g.' . $this->column('scope') . ' = :scope',
            $this->scenarioPredicate('g.' . $this->column('scenario'), $scenario, $params),
        ];
    }

    /** The order of the document requirements (2.18.0, extracted from findDocumentRules()). */
    private function documentOrder(): string
    {
        return sprintf('t.%s, g.%s, g.%s, t.%s', $this->column('sort_order'), $this->column('sort_order'), $this->column('code'), $this->column('id'));
    }

    /**
     * Adds the validity window of withAsOf() to a rule query, when set.
     *
     * @param list<string> $where Predicates, extended in place (two: valid_from, valid_until)
     * @param array<string, string> $params Bound parameters, extended in place
     */
    private function addValidityWindow(array &$where, array &$params): void
    {
        if ($this->asOf === null) {
            return;
        }
        $day = $this->asOf->format('Y-m-d');
        $from = $this->column('valid_from');
        $until = $this->column('valid_until');
        $where[] = "({$from} IS NULL OR {$from} <= :as_of_from)";
        $where[] = "({$until} IS NULL OR {$until} >= :as_of_until)";
        $params[':as_of_from'] = $day;
        $params[':as_of_until'] = $day;
    }

    /**
     * Select list of the rule table: RULE_COLUMNS, then the columns of RULE_COLUMNS_SINCE_2_4 and
     * RULE_COLUMNS_SINCE_2_13 that are mapped.
     */
    private function ruleSelectList(): string
    {
        $columns = self::RULE_COLUMNS;
        foreach ([...self::RULE_COLUMNS_SINCE_2_4, ...self::RULE_COLUMNS_SINCE_2_13] as $optional) {
            if (isset($this->columns[$optional])) {
                $columns[] = $optional;
            }
        }

        return implode(', ', array_map(fn(string $c): string => $this->selectColumn('', $c), $columns));
    }

    /**
     * Real column name of a canonical column.
     */
    private function column(string $canonical): string
    {
        return $this->columns[$canonical];
    }

    /**
     * Select item reading a canonical column under its canonical alias (`real AS canonical`, or the
     * bare column when both names coincide and there is no table alias).
     *
     * @param string $alias Table alias ('' = none)
     * @param string $canonical Canonical column
     * @return string
     */
    private function selectColumn(string $alias, string $canonical): string
    {
        $real = $this->column($canonical);
        $reference = $alias !== '' ? $alias . '.' . $real : $real;

        return ($alias === '' && $real === $canonical) ? $reference : $reference . ' AS ' . $canonical;
    }

    /**
     * Builds the scenario predicate: scope-global rows always; the requested scenario when given.
     *
     * @param string $column Column reference (optionally alias-qualified)
     * @param string|null $scenario Requested scenario; null = scope-global rows only
     * @param array<string, string> $params Bound parameters, extended in place
     * @return string
     */
    private function scenarioPredicate(string $column, ?string $scenario, array &$params): string
    {
        if ($scenario === null || $scenario === '') {
            return "({$column} IS NULL OR {$column} = '')";
        }

        $params[':scenario'] = $scenario;

        return "({$column} = :scenario OR {$column} IS NULL OR {$column} = '')";
    }

    /**
     * Decodes the `parameters` JSON column and drops the applicability keys it may carry (English or
     * legacy Portuguese), so that the columns stay the single source of product, plan and validity
     * restrictions.
     *
     * @param array<string, mixed> $row Row keyed by canonical column
     * @return array<string, mixed>
     * @throws RuleEngineException When `parameters` is not a JSON object
     */
    private function normalizeRuleRow(array $row): array
    {
        $raw = $row['parameters'] ?? null;
        $parameters = [];

        if (is_string($raw) && trim($raw) !== '') {
            try {
                $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                throw new RuleEngineException(sprintf(
                    'Rule "%s": column %s is not valid JSON (%s).',
                    (string) ($row['code'] ?? '?'),
                    $this->column('parameters'),
                    $e->getMessage()
                ), 0, $e);
            }
            if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                throw new RuleEngineException(sprintf(
                    'Rule "%s": column %s must hold a JSON object.',
                    (string) ($row['code'] ?? '?'),
                    $this->column('parameters')
                ));
            }
            $parameters = $decoded;
        }

        foreach (RuleDefinition::LEGACY_APPLICABILITY_COLUMNS as $column => $legacy) {
            unset($parameters[$column], $parameters[$legacy]);
        }
        $row['parameters'] = $parameters;

        return $row;
    }

    /**
     * Runs a parameterized query and returns its rows with lowercase column keys.
     *
     * @param string $sql
     * @param array<string, string> $params
     * @return list<array<string, mixed>>
     * @throws RuleEngineException When the driver reports an error
     */
    private function fetchAll(string $sql, array $params): array
    {
        try {
            $statement = $this->pdo->prepare($sql);
            if (!$statement instanceof PDOStatement) {
                throw $this->queryError($this->pdo->errorInfo());
            }
            foreach ($params as $name => $value) {
                $statement->bindValue($name, $value, PDO::PARAM_STR);
            }
            if (!$statement->execute()) {
                throw $this->queryError($statement->errorInfo());
            }
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            throw new RuleEngineException('Rule catalog query failed: ' . $e->getMessage(), 0, $e);
        }

        return array_map(static fn(array $row): array => array_change_key_case($row, CASE_LOWER), $rows);
    }

    /**
     * @param array<int, mixed> $errorInfo PDO errorInfo() triple
     * @return RuleEngineException
     */
    private function queryError(array $errorInfo): RuleEngineException
    {
        return new RuleEngineException(sprintf(
            'Rule catalog query failed: [%s] %s',
            (string) ($errorInfo[0] ?? ''),
            (string) ($errorInfo[2] ?? 'unknown driver error')
        ));
    }
}
