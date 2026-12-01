<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IDocumentMatrixStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IDocumentRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleTypeCatalog;
use Antevemus\ASpecification\Engine\Exceptions\LegacyVocabularyException;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use InvalidArgumentException;

/**
 * InMemoryRuleCatalog - In-Memory Rule and Document Catalog
 *
 * In-memory implementation of IRuleCatalog designed for unit testing, isolated
 * development environments, and rapid dynamic rule compilation.
 *
 * Features:
 * - Fluent in-memory storage of business rules and document requirements
 * - Filtering by operational scope, business scenario, and active status
 * - Exact scope/scenario matching for documents (no cross-scope leakage); null scenario = scope-global only
 * - Native descending priority sorting
 * - Applicability filters (product_code, plan_code, reference_date) read from the rule's parameters (RN-17);
 *   the Portuguese keys of 1.6.x (read as legacy from 1.7.0 to 1.14.x) are refused since 2.0.0, in the
 *   filters and in the parameters, with LegacyVocabularyException
 * - Lookup of one active rule by its code (findRuleByCode(), 2.4.0, forward 041)
 * - The rules of one type across every scenario (findRulesByType(), IRuleTypeCatalog, 2.5.0, forward 048,
 *   D4), ordered by priority descending then code, for RulePrecedence
 * - The rules of one type with the inactive ones (findRulesByTypeWithInactive(), IRuleStateCatalog, 2.17.0,
 *   forward 066, D1), for RulePrecedence::findRuleState(): the validity window narrows the inactive rules only
 * - The state of the document requirement matrix (findDocumentMatrixState(), IDocumentMatrixStateCatalog, 2.18.0,
 *   forward 068, D2): addDocumentGroup() declares a group, its switch and its existence without requirements; a
 *   requirement belongs to the declared group of its code (same scope and scenario, refused otherwise), or to a group
 *   that is on when none is declared, so a catalog without declared groups answers findDocumentRules() as before. The
 *   requirements of a group switched off are left out of findDocumentRules(), as the join of PdoRuleCatalog does
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class InMemoryRuleCatalog implements IRuleCatalog, IRuleTypeCatalog, IRuleStateCatalog, IDocumentMatrixStateCatalog
{
    /** Reserved `$filters` key: product code the validation is about (RN-17). */
    public const FILTER_PRODUCT = 'product_code';

    /** Reserved `$filters` key: plan code the validation is about (RN-17). */
    public const FILTER_PLAN = 'plan_code';

    /** Reserved `$filters` key: reference date for the validity window (RN-17). */
    public const FILTER_REFERENCE_DATE = 'reference_date';

    /**
     * Portuguese names of the reserved `$filters` keys up to 1.6.x (canonical => legacy), read as legacy
     * until 1.14.x; refused since 2.0.0 (LegacyVocabularyException): the filters usually come from the
     * validation context, and a key that is not read silently changes which rules apply.
     */
    public const LEGACY_FILTER_KEYS = [
        self::FILTER_PRODUCT => 'codigo_produto',
        self::FILTER_PLAN => 'codigo_plano',
        self::FILTER_REFERENCE_DATE => 'data_referencia',
    ];

    /** @var list<IRuleDefinition> */
    private array $rules = [];

    /** @var list<IDocumentRuleDefinition> */
    private array $documentRules = [];

    /** @var array<string, array{scope: string, scenario: ?string, active: bool}> Declared document groups by code (2.18.0) */
    private array $documentGroups = [];

    /**
     * @param list<IRuleDefinition> $rules Initial rules collection
     * @param list<IDocumentRuleDefinition> $documentRules Initial document requirements collection
     */
    public function __construct(array $rules = [], array $documentRules = [])
    {
        foreach ($rules as $rule) {
            $this->addRule($rule);
        }
        foreach ($documentRules as $docRule) {
            $this->addDocumentRule($docRule);
        }
    }

    /**
     * Adds a business rule to the catalog.
     *
     * @param IRuleDefinition $rule
     * @return self
     */
    public function addRule(IRuleDefinition $rule): self
    {
        $this->rules[] = $rule;
        return $this;
    }

    /**
     * Adds a document requirement to the catalog.
     *
     * @param IDocumentRuleDefinition $documentRule
     * @return self
     * @throws InvalidArgumentException When its group was declared (addDocumentGroup(), 2.18.0) with another scope or
     *                                  scenario
     */
    public function addDocumentRule(IDocumentRuleDefinition $documentRule): self
    {
        $group = $this->documentGroups[$documentRule->getGroupCode()] ?? null;
        if ($group !== null) {
            self::assertSameReach($documentRule, $group);
        }
        $this->documentRules[] = $documentRule;
        return $this;
    }

    /**
     * Declares a document requirement group (2.18.0, forward 068, D2): its scope, its scenario and its switch, as a row of
     * `document_requirement_group`. A declared group exists even without requirements (findDocumentMatrixState() tells it
     * from no group), and the requirements of a group switched off are left out of findDocumentRules(). A requirement
     * whose group was not declared belongs to a group that is on, as before 2.18.0.
     *
     * @param string $code Group code (unique, as the reference DDL)
     * @param string $scope Operational scope (never empty)
     * @param string|null $scenario Scenario within the scope; null or '' = the whole scope
     * @param bool $active Whether the group is on
     * @return self
     * @throws InvalidArgumentException When the code was declared already, the scope is empty, or a requirement of the
     *                                  code was added with another scope or scenario
     */
    public function addDocumentGroup(string $code, string $scope, ?string $scenario = null, bool $active = true): self
    {
        if (array_key_exists($code, $this->documentGroups)) {
            throw new InvalidArgumentException(sprintf('Document requirement group "%s" was declared already.', $code));
        }
        if (trim($scope) === '') {
            throw new InvalidArgumentException(sprintf('Document requirement group "%s" must declare a non-empty operational scope.', $code));
        }
        $group = ['scope' => $scope, 'scenario' => $scenario === '' ? null : $scenario, 'active' => $active];
        foreach ($this->documentRules as $documentRule) {
            if ($documentRule->getGroupCode() === $code) {
                self::assertSameReach($documentRule, $group);
            }
        }
        $this->documentGroups[$code] = $group;
        return $this;
    }

    /** {@inheritdoc} */
    public function findRules(string $scope, ?string $scenario = null, array $filters = []): array
    {
        // Refused even when no rule would read it (2.0.0): the caller must learn the key is dead.
        LegacyVocabularyException::assertNoLegacyKeys($filters, array_flip(self::LEGACY_FILTER_KEYS), 'filter (validation context) key');

        $matched = [];

        foreach ($this->rules as $rule) {
            if (!$rule->isActive()) {
                continue;
            }

            $ruleScope = $rule->getScope();
            // Global rule (null scope) or matching scope
            if ($ruleScope !== null && $ruleScope !== '' && $ruleScope !== $scope) {
                continue;
            }

            $ruleScenario = $rule->getScenario();
            // Rule without scenario applies to the whole scope. A rule bound to a scenario only
            // applies when that exact scenario is requested: validating without a scenario means
            // "scope-global rules only", never "every scenario at once".
            if ($ruleScenario !== null && $ruleScenario !== '' && ($scenario === null || $ruleScenario !== $scenario)) {
                continue;
            }

            if (!$this->ruleMatchesFilters($rule, $filters)) {
                continue;
            }

            $matched[] = $rule;
        }

        // Sort by descending priority
        usort($matched, fn(IRuleDefinition $a, IRuleDefinition $b) => $b->getPriority() <=> $a->getPriority());

        return $matched;
    }

    /**
     * {@inheritdoc}
     *
     * Same scope and applicability pass as findRules(), without the scenario; ordered by priority
     * descending, then code ascending (strcmp), so the order never depends on the order of insertion
     * (2.5.0, forward 048, D4).
     */
    public function findRulesByType(string $scope, string $ruleType, array $filters = []): array
    {
        LegacyVocabularyException::assertNoLegacyKeys($filters, array_flip(self::LEGACY_FILTER_KEYS), 'filter (validation context) key');

        $matched = [];
        foreach ($this->rules as $rule) {
            if (!$rule->isActive() || $rule->getRuleType() !== $ruleType) {
                continue;
            }
            $ruleScope = $rule->getScope();
            if ($ruleScope !== null && $ruleScope !== '' && $ruleScope !== $scope) {
                continue;
            }
            if (!$this->ruleMatchesFilters($rule, $filters)) {
                continue;
            }
            $matched[] = $rule;
        }

        usort(
            $matched,
            static fn(IRuleDefinition $a, IRuleDefinition $b): int => ($b->getPriority() <=> $a->getPriority()) ?: strcmp($a->getCode(), $b->getCode())
        );

        return $matched;
    }

    /**
     * {@inheritdoc}
     *
     * The pass of findRulesByType() without the `active` filter, `reference_date` applied to the inactive rules
     * only; a `reference_date` that is not a date is refused even when no rule reads it (2.17.0, forward 066, D1).
     */
    public function findRulesByTypeWithInactive(string $scope, string $ruleType, array $filters = []): array
    {
        LegacyVocabularyException::assertNoLegacyKeys($filters, array_flip(self::LEGACY_FILTER_KEYS), 'filter (validation context) key');
        $reference = self::filterValue($filters, self::FILTER_REFERENCE_DATE);
        if ($reference !== null) {
            self::toDay($reference, self::FILTER_REFERENCE_DATE);
        }
        $whateverTheWindow = $filters;
        unset($whateverTheWindow[self::FILTER_REFERENCE_DATE]);

        $matched = [];
        foreach ($this->rules as $rule) {
            if ($rule->getRuleType() !== $ruleType) {
                continue;
            }
            $ruleScope = $rule->getScope();
            if ($ruleScope !== null && $ruleScope !== '' && $ruleScope !== $scope) {
                continue;
            }
            if (!$this->ruleMatchesFilters($rule, $rule->isActive() ? $whateverTheWindow : $filters)) {
                continue;
            }
            $matched[] = $rule;
        }

        usort(
            $matched,
            static fn(IRuleDefinition $a, IRuleDefinition $b): int => ($b->getPriority() <=> $a->getPriority()) ?: strcmp($a->getCode(), $b->getCode())
        );

        return $matched;
    }

    /**
     * {@inheritdoc}
     *
     * The first active rule added with the code (2.4.0, forward 041).
     */
    public function findRuleByCode(string $code): ?IRuleDefinition
    {
        foreach ($this->rules as $rule) {
            if ($rule->isActive() && $rule->getCode() === $code) {
                return $rule;
            }
        }

        return null;
    }

    /** {@inheritdoc} */
    public function findDocumentRules(string $scope, ?string $scenario = null): array
    {
        $matched = [];

        foreach ($this->documentRules as $docRule) {
            if (!$docRule->isActive() || !$this->groupIsOn($docRule->getGroupCode())) {
                continue;
            }

            if ($this->documentRuleMatches($docRule, $scope, $scenario)) {
                $matched[] = $docRule;
            }
        }

        // Sort by order column
        usort($matched, fn(IDocumentRuleDefinition $a, IDocumentRuleDefinition $b) => $a->getSortOrder() <=> $b->getSortOrder());

        return $matched;
    }

    /**
     * {@inheritdoc}
     *
     * `rules` is findDocumentRules() with the same arguments; the declared groups switched off that apply, and the
     * requirements switched off whose group is on (declared or not) and applies, fill the two lists (2.18.0, forward 068,
     * D2).
     */
    public function findDocumentMatrixState(string $scope, ?string $scenario = null): DocumentMatrixState
    {
        $rules = $this->findDocumentRules($scope, $scenario);
        $inactiveGroups = [];
        foreach ($this->documentGroups as $code => $group) {
            if (!$group['active'] && $group['scope'] === $scope && ($group['scenario'] === null || ($scenario !== null && $group['scenario'] === $scenario))) {
                $inactiveGroups[] = (string) $code;
            }
        }
        $inactiveRequirements = [];
        foreach ($this->documentRules as $docRule) {
            if (!$docRule->isActive() && $this->groupIsOn($docRule->getGroupCode()) && $this->documentRuleMatches($docRule, $scope, $scenario)) {
                $inactiveRequirements[] = new DocumentRequirementKey($docRule->getGroupCode(), $docRule->getDocumentTypeCode(), $docRule->getAlternativeSetCode());
            }
        }

        return new DocumentMatrixState(
            match (true) {
                $rules !== [] => RuleStateKind::Active,
                $inactiveGroups !== [] || $inactiveRequirements !== [] => RuleStateKind::Inactive,
                default => RuleStateKind::Missing,
            },
            $rules,
            $inactiveGroups,
            $inactiveRequirements
        );
    }

    /**
     * Decides whether a rule applies under the applicability filters (RN-17, BUG-20261007-ZB6A).
     *
     * Reads the rule's restrictions from `getParameters()` (`product_code`, `plan_code`, `valid_from`,
     * `valid_until`) and the reserved keys of `$filters`, with AND semantics mirroring scope and
     * scenario: a restriction only passes when the filter brings the same value, so a missing filter
     * excludes every restricted rule and never excludes a global one. The validity window is evaluated
     * only when `reference_date` is given (inclusive, by day). Unknown filter keys are ignored, except
     * the Portuguese names of the reserved keys and of the restrictions (1.6.x), refused since 2.0.0.
     *
     * @param IRuleDefinition $rule
     * @param array<string, mixed> $filters
     * @return bool
     * @throws InvalidArgumentException When a date value cannot be read as a date
     * @throws LegacyVocabularyException When the filters or the rule parameters use a Portuguese key of 1.x
     */
    protected function ruleMatchesFilters(IRuleDefinition $rule, array $filters): bool
    {
        $restrictions = $rule->getParameters();
        RuleDefinition::assertNoLegacyParameters($restrictions, $rule->getCode());

        foreach ([self::FILTER_PRODUCT, self::FILTER_PLAN] as $key) {
            $required = self::restriction($restrictions, $key);
            if ($required === null || $required === '') {
                continue;
            }
            $given = self::filterValue($filters, $key);
            if (!is_scalar($given) || !is_scalar($required) || (string) $given !== (string) $required) {
                return false;
            }
        }

        $reference = self::filterValue($filters, self::FILTER_REFERENCE_DATE);
        if ($reference === null) {
            return true;
        }
        $day = self::toDay($reference, self::FILTER_REFERENCE_DATE);

        $start = self::restriction($restrictions, 'valid_from');
        if ($start !== null && $start !== '' && self::toDay($start, 'valid_from') > $day) {
            return false;
        }

        $end = self::restriction($restrictions, 'valid_until');
        if ($end !== null && $end !== '' && self::toDay($end, 'valid_until') < $day) {
            return false;
        }

        return true;
    }

    /**
     * Reads a reserved `$filters` key. Its Portuguese name of 1.6.x (read as fallback up to 1.14.x) is
     * refused since 2.0.0.
     *
     * @param array<string, mixed> $filters
     * @param string $key One of the FILTER_* constants
     * @return mixed
     * @throws LegacyVocabularyException When $filters carries the Portuguese name of a reserved key
     */
    public static function filterValue(array $filters, string $key): mixed
    {
        LegacyVocabularyException::assertNoLegacyKeys($filters, array_flip(self::LEGACY_FILTER_KEYS), 'filter (validation context) key');

        return $filters[$key] ?? null;
    }

    /**
     * Reads an applicability restriction from the rule parameters.
     *
     * @param array<string, mixed> $parameters
     * @param string $key One of RuleDefinition::APPLICABILITY_COLUMNS
     * @return mixed
     */
    private static function restriction(array $parameters, string $key): mixed
    {
        return $parameters[$key] ?? null;
    }

    /**
     * Normalizes a date value (DateTimeInterface or date string) to `Y-m-d`.
     *
     * @param mixed $value
     * @param string $field Name used in the error message
     * @return string
     * @throws InvalidArgumentException When the value is not a readable date
     */
    private static function toDay(mixed $value, string $field): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (is_string($value) && $value !== '') {
            try {
                return (new DateTimeImmutable($value))->format('Y-m-d');
            } catch (Exception) {
                // falls through to the typed error below
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Rule applicability value "%s" must be a DateTimeInterface or a date string, %s given.',
            $field,
            is_string($value) ? '"' . $value . '"' : get_debug_type($value)
        ));
    }

    /** Whether the group of a code is on: a declared group by its switch, a group never declared always (2.18.0). */
    private function groupIsOn(string $code): bool
    {
        return $this->documentGroups[$code]['active'] ?? true;
    }

    /**
     * Refuses a requirement whose scope or scenario is not the one of its declared group (2.18.0): in the matrix the
     * requirement takes both from its group, so they never differ.
     *
     * @param array{scope: string, scenario: ?string, active: bool} $group
     * @throws InvalidArgumentException
     */
    private static function assertSameReach(IDocumentRuleDefinition $documentRule, array $group): void
    {
        $scenario = $documentRule->getScenario();
        if ($documentRule->getScope() !== $group['scope'] || ($scenario === '' ? null : $scenario) !== $group['scenario']) {
            throw new InvalidArgumentException(sprintf(
                'Document requirement "%s" of group "%s" must have the scope and the scenario of its group.',
                $documentRule->getDocumentTypeCode(),
                $documentRule->getGroupCode()
            ));
        }
    }

    /**
     * Decides whether a document requirement belongs to the requested scope and scenario.
     *
     * Matching is exact on the declared scope and scenario: the scope must be equal; a declared
     * scenario must be equal to the requested one; a null scenario applies to the whole scope.
     * Validating without a scenario (null) only returns scope-global documents. The group code is
     * an identifier and never takes part in matching, so nothing can leak between scopes.
     *
     * @param IDocumentRuleDefinition $docRule
     * @param string $scope
     * @param string|null $scenario
     * @return bool
     */
    protected function documentRuleMatches(IDocumentRuleDefinition $docRule, string $scope, ?string $scenario): bool
    {
        if ($docRule->getScope() !== $scope) {
            return false;
        }

        $docScenario = $docRule->getScenario();
        if ($docScenario === null || $docScenario === '') {
            return true;
        }

        return $scenario !== null && $docScenario === $scenario;
    }
}
