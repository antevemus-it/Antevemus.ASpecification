<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Contracts\Engine;

/**
 * IRuleStateCatalog - The Rules of One Type With the Inactive Ones (2.17.0, forward 066, D1)
 *
 * IRuleCatalog and IRuleTypeCatalog read active rules only, so for RulePrecedence::findRule() a rule switched off
 * and a rule that does not exist are the same null. An application that tells the two apart (a rule switched off is
 * a choice of whoever configures the catalog and turns the check off; a rule that is missing, or active out of its
 * validity window, is a configuration gap that stops the operation) needs the rows the active reads leave out.
 * findRulesByTypeWithInactive() returns them in one read, and RulePrecedence::findRuleState() decides the state
 * (RuleState: Active, Inactive or Missing).
 *
 * A capability apart, as IRuleTypeCatalog (2.5.0): IRuleCatalog and IRuleTypeCatalog gain no method, so a class
 * implementing them outside the library keeps working untouched. It extends IRuleTypeCatalog because the active
 * read of a type is part of the answer (RulePrecedence::findRule()). Implemented by InMemoryRuleCatalog and
 * PdoRuleCatalog; CachedRuleCatalog::decorate() keeps it (CachedRuleStateCatalog).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Contracts\Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IRuleStateCatalog extends IRuleTypeCatalog
{
    /**
     * The rules of one type for the scope, active and inactive, from every scenario, in the order of
     * findRulesByType(): priority descending, then `code` ascending (byte order).
     *
     * Scope, product and plan narrow every rule exactly as in findRulesByType() (a rule with a null or empty scope
     * applies to every scope; a rule restricted to a product or a plan only when the filter brings its value), and
     * the Portuguese keys of 1.6.x are refused. The validity window (`reference_date` of `$filters` and the
     * catalog's own validity filter, such as PdoRuleCatalog::withAsOf()) narrows only the INACTIVE rules, the
     * same cut as the active read: an inactive rule out of its window is no configuration and is left out. An
     * active rule is returned whatever its window, so that the caller can tell "active, but out of its window"
     * (a configuration missing) from "no rule at all"; the active rules within their window are the ones
     * findRulesByType() returns with the same arguments. Whether a rule is active is the `active` flag the active
     * reads filter on (`active = 'Y'` in PdoRuleCatalog). The scenario is not filtered: the caller chooses
     * (RulePrecedence::findRuleState()).
     *
     * @param string $scope Operational scope
     * @param string $ruleType Technical rule type (exact match)
     * @param array<string, mixed> $filters Validation context; reserved keys product_code, plan_code, reference_date
     * @return list<IRuleDefinition>
     */
    public function findRulesByTypeWithInactive(string $scope, string $ruleType, array $filters = []): array;
}
