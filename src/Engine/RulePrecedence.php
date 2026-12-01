<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleTypeCatalog;
use LogicException;

/**
 * RulePrecedence - The Most Specific Rule of a Type (2.5.0, forward 048, D5)
 *
 * A catalog may hold several active rules of one type for a scope: a generic one and one per scenario, or
 * one restricted to a product or a plan. The application wants the one that applies; IRuleCatalog
 * findRules() keeps its order (priority first, so a specific rule may come after a generic one with a
 * higher priority, which is the order of the failures in a verdict), and this class answers the question
 * with an explicit precedence, the same over any catalog:
 *
 * 1. the requested scenario over a scope-global rule (a rule of another scenario never applies);
 * 2. a plan restriction over a product restriction over no restriction (the rules come from a catalog
 *    with the filters of the validation, so a restriction present on a rule is one the filters met);
 * 3. the higher priority;
 * 4. the smaller `code` in byte order (strcmp): the code is the primary key of the catalog, so no tie
 *    remains and the answer never depends on the order in which the rules were read or added.
 *
 * Pure and static: it reads only the rules given (inactive rules and rules of other types are ignored).
 * findRule() reads them from a catalog in one query when the catalog implements IRuleTypeCatalog, or
 * through findRules() filtered by type otherwise (the same answer, more rows read).
 *
 * Since 2.17.0 (forward 066):
 * - findRuleState() (D2) tells an active rule from one switched off and from one missing (RuleState), over a catalog
 *   implementing IRuleStateCatalog; its `rule` is always the one findRule() answers for the same arguments;
 * - restrictionOf() (D4) is public: the level of the precedence a rule stands on (RuleRestriction: plan, product,
 *   none), the same reading the precedence makes; the order of the precedence does not change.
 *
 * Since 2.18.0 (forward 068, D1) findRuleState() decides between Inactive and Missing by the generic rule only (no plan
 * and no product: restrictionOf() = None; a rule of a scenario without plan nor product is the generic one of that
 * scenario): a specific rule switched off, or active out of its validity window, decides nothing.
 *
 * <code>
 * $rule = RulePrecedence::findRule($catalog, 'claim', 'claim_deadline', 'occupied');   // the scenario's, or the generic one
 * $byScenario = RulePrecedence::byScenario($catalog->findRulesByType('claim', 'debt_coverage'), 'debt_coverage');
 * $state = RulePrecedence::findRuleState($catalog, 'claim', 'claim_deadline', 'occupied');   // Active, Inactive or Missing
 * </code>
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RulePrecedence
{
    private function __construct()
    {
    }

    /**
     * The most specific active rule of the type for the scenario, or null when none applies.
     *
     * With a scenario, the candidates are the scope-global rules and the rules of that exact scenario;
     * with null (or ''), only the scope-global ones, as in IRuleCatalog::findRules().
     *
     * @param iterable<IRuleDefinition> $rules Rules read from a catalog (any order)
     * @param string $ruleType Technical rule type (exact match)
     * @param string|null $scenario Requested scenario; null = scope-global rules only
     * @return IRuleDefinition|null
     */
    public static function mostSpecific(iterable $rules, string $ruleType, ?string $scenario): ?IRuleDefinition
    {
        $scenario = ($scenario === null || $scenario === '') ? null : $scenario;
        $best = null;
        foreach ($rules as $rule) {
            if (!$rule->isActive() || $rule->getRuleType() !== $ruleType) {
                continue;
            }
            $ruleScenario = self::scenarioOf($rule);
            if ($ruleScenario !== null && $ruleScenario !== $scenario) {
                continue;
            }
            if ($best === null || self::compare($rule, $best) < 0) {
                $best = $rule;
            }
        }

        return $best;
    }

    /**
     * The most specific active rule of the type of each scenario that has one, by scenario (the scenarios
     * in byte order, as scenariosOf()); scope-global rules are not listed.
     *
     * @param iterable<IRuleDefinition> $rules Rules read from a catalog (any order)
     * @param string $ruleType Technical rule type (exact match)
     * @return array<string, IRuleDefinition>
     */
    public static function byScenario(iterable $rules, string $ruleType): array
    {
        $rules = is_array($rules) ? $rules : iterator_to_array($rules, false);
        $byScenario = [];
        foreach (self::scenariosOf($rules, $ruleType) as $scenario) {
            $rule = self::mostSpecific($rules, $ruleType, $scenario);
            if ($rule !== null) {
                $byScenario[$scenario] = $rule;
            }
        }

        return $byScenario;
    }

    /**
     * The distinct scenarios (not null, not empty) of the active rules of the type, in byte order.
     *
     * @param iterable<IRuleDefinition> $rules
     * @param string $ruleType Technical rule type (exact match)
     * @return list<string>
     */
    public static function scenariosOf(iterable $rules, string $ruleType): array
    {
        $scenarios = [];
        foreach ($rules as $rule) {
            $scenario = self::scenarioOf($rule);
            if ($scenario !== null && $rule->isActive() && $rule->getRuleType() === $ruleType) {
                $scenarios[$scenario] = $scenario;
            }
        }
        usort($scenarios, 'strcmp');   // usort() also renumbers the list

        return $scenarios;
    }

    /**
     * The most specific rule of the type for the scope and the scenario, read from the catalog with the
     * applicability filters (`product_code`, `plan_code`, `reference_date`).
     *
     * @param IRuleCatalog $catalog Any catalog; one implementing IRuleTypeCatalog is read in one query
     * @param string $scope Operational scope
     * @param string $ruleType Technical rule type (exact match)
     * @param string|null $scenario Requested scenario; null = scope-global rules only
     * @param array<string, mixed> $filters Validation context (reserved keys only)
     * @return IRuleDefinition|null
     */
    public static function findRule(
        IRuleCatalog $catalog,
        string $scope,
        string $ruleType,
        ?string $scenario = null,
        array $filters = []
    ): ?IRuleDefinition {
        $rules = $catalog instanceof IRuleTypeCatalog
            ? $catalog->findRulesByType($scope, $ruleType, $filters)
            : $catalog->findRules($scope, $scenario, $filters);

        return self::mostSpecific($rules, $ruleType, $scenario);
    }

    /**
     * Whether a rule of the type applies, was switched off, or is missing, for the scope, the scenario and the
     * applicability filters (2.17.0, forward 066, D2; the decision by the generic rule since 2.18.0, forward 068, D1):
     *
     * 1. Active when findRule() with the same arguments answers a rule; `rule` is exactly that rule;
     * 2. otherwise Missing when an active GENERIC candidate exists out of its validity window (a configuration gap, not
     *    a choice);
     * 3. otherwise Inactive when an inactive GENERIC candidate exists (switched off: the check is off);
     * 4. otherwise Missing.
     *
     * A candidate is a rule of the type of the scope (or global), of the requested scenario or of none, whose product and
     * plan restrictions the filters meet; an inactive one counts only within its validity window. A generic candidate is
     * one without plan and product (restrictionOf() = RuleRestriction::None); with a scenario and without plan nor
     * product, it is the generic rule of that scenario. A specific rule (of a plan or a product) decides nothing in rules
     * 2 and 3: switched off, it does not make the state Inactive (without a generic rule switched off the state is
     * Missing), and active out of its window it does not make it Missing (the state falls to the generic one, as the
     * precedence would if the specific rule did not exist). A specific rule switched off does not cancel a generic one
     * that is active either: the state is Active with the generic one, as findRule() answers. When findRule() answers
     * (Active, the common case) the catalog is read once and `inactive` is empty; otherwise
     * IRuleStateCatalog::findRulesByTypeWithInactive() is read too, and `inactive` lists every inactive candidate,
     * specific ones included, in the order of the precedence, also when the state is Missing (what to switch on).
     *
     * @param IRuleCatalog $catalog A catalog implementing IRuleStateCatalog (InMemoryRuleCatalog, PdoRuleCatalog,
     *                              CachedRuleCatalog::decorate() over either)
     * @param string $scope Operational scope
     * @param string $ruleType Technical rule type (exact match)
     * @param string|null $scenario Requested scenario; null = scope-global rules only
     * @param array<string, mixed> $filters Validation context (reserved keys only)
     * @return RuleState
     * @throws LogicException When the catalog does not implement IRuleStateCatalog: without it an inactive rule and
     *                        a missing one cannot be told apart, and the state is never guessed
     */
    public static function findRuleState(
        IRuleCatalog $catalog,
        string $scope,
        string $ruleType,
        ?string $scenario = null,
        array $filters = []
    ): RuleState {
        if (!$catalog instanceof IRuleStateCatalog) {
            throw new LogicException(sprintf(
                'RulePrecedence::findRuleState() needs a catalog implementing %s (the rules of a type with the inactive ones), %s given: '
                . 'InMemoryRuleCatalog, PdoRuleCatalog and CachedRuleCatalog::decorate() over them implement it.',
                IRuleStateCatalog::class,
                get_debug_type($catalog)
            ));
        }

        $rule = self::findRule($catalog, $scope, $ruleType, $scenario, $filters);
        if ($rule !== null) {
            return new RuleState(RuleStateKind::Active, $rule);
        }
        $scenario = ($scenario === null || $scenario === '') ? null : $scenario;
        $genericOutOfWindow = false;
        $genericInactive = false;
        $inactive = [];
        foreach ($catalog->findRulesByTypeWithInactive($scope, $ruleType, $filters) as $candidate) {
            $candidateScenario = self::scenarioOf($candidate);
            if ($candidate->getRuleType() !== $ruleType || ($candidateScenario !== null && $candidateScenario !== $scenario)) {
                continue;
            }
            $generic = self::restrictionOf($candidate) === RuleRestriction::None;
            if ($candidate->isActive()) {
                // findRule() answered nothing, so an active candidate is one out of its validity window; a specific one
                // decides nothing (2.18.0, forward 068, D1)
                $genericOutOfWindow = $genericOutOfWindow || $generic;
                continue;
            }
            $genericInactive = $genericInactive || $generic;
            $inactive[] = $candidate;
        }
        usort($inactive, self::compare(...));

        return new RuleState(
            !$genericOutOfWindow && $genericInactive ? RuleStateKind::Inactive : RuleStateKind::Missing,
            null,
            $inactive
        );
    }

    /**
     * The level of the precedence a rule stands on (2.17.0, forward 066, D4): Plan when it carries a `plan_code`,
     * Product when it carries a `product_code` and no plan, None otherwise (null or empty = no restriction). The
     * same reading the precedence makes (compare()).
     */
    public static function restrictionOf(IRuleDefinition $rule): RuleRestriction
    {
        $parameters = $rule->getParameters();
        if (self::isRestricted($parameters[InMemoryRuleCatalog::FILTER_PLAN] ?? null)) {
            return RuleRestriction::Plan;
        }

        return self::isRestricted($parameters[InMemoryRuleCatalog::FILTER_PRODUCT] ?? null) ? RuleRestriction::Product : RuleRestriction::None;
    }

    /**
     * Orders two candidate rules by precedence: negative when $a is more specific than $b.
     */
    public static function compare(IRuleDefinition $a, IRuleDefinition $b): int
    {
        return (self::scenarioOf($b) !== null) <=> (self::scenarioOf($a) !== null)
            ?: self::restrictionLevel($b) <=> self::restrictionLevel($a)
            ?: $b->getPriority() <=> $a->getPriority()
            ?: strcmp($a->getCode(), $b->getCode());
    }

    /**
     * 2 = restricted to a plan, 1 = restricted to a product, 0 = no restriction.
     */
    private static function restrictionLevel(IRuleDefinition $rule): int
    {
        return match (self::restrictionOf($rule)) {
            RuleRestriction::Plan => 2,
            RuleRestriction::Product => 1,
            RuleRestriction::None => 0,
        };
    }

    private static function isRestricted(mixed $value): bool
    {
        return $value !== null && $value !== '';
    }

    private static function scenarioOf(IRuleDefinition $rule): ?string
    {
        $scenario = $rule->getScenario();

        return ($scenario === null || $scenario === '') ? null : $scenario;
    }
}
