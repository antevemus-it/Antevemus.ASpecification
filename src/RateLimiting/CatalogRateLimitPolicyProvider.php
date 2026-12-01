<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Engine\RulePrecedence;
use Antevemus\ASpecification\Engine\RuleStateKind;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitConfigurationException;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitPolicyMissingException;
use InvalidArgumentException;

/**
 * CatalogRateLimitPolicyProvider - A Policy Whose Numbers Come From the Rule Catalog
 *
 * Builds a RateLimitPolicy from the rule catalog (2.19.0, forward 069, D6): for each CatalogRateLimitRule it reads
 * RulePrecedence::findRuleState() for its rule type, with the scope, the scenario and the applicability filters
 * (`product_code`, `plan_code`, `reference_date`), so the most specific rule applies, as everywhere else in the
 * catalog:
 *
 * | State    | Effect                                                                                        |
 * |----------|-----------------------------------------------------------------------------------------------|
 * | Active   | the limit is the integer value of the rule (`getIntValue()`, >= 0, 0 = ban), the window its     |
 * |          | parameter `window_seconds` (an int >= 1); a rule switched on without either one is a           |
 * |          | RateLimitConfigurationException, never a default                                              |
 * | Inactive | the rule does not limit; the policy lists it in `inactiveRules`, and so does every decision     |
 * | Missing  | RateLimitPolicyMissingException: the caller refuses the operation and logs it                  |
 *
 * The name of each rule, not its numbers, makes the key of its counter, so changing the limit or the window in the
 * catalog never empties a counter. The catalog is read on every call: give it a CachedRuleCatalog::decorate() over the
 * catalog with a MemoizedCatalogVersion, so that a request does not read the catalog once per rule.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class CatalogRateLimitPolicyProvider
{
    /** The parameter of a rule of the catalog that holds the window, in seconds. */
    public const WINDOW_PARAMETER = 'window_seconds';

    /**
     * @param IRuleCatalog $catalog A catalog implementing IRuleStateCatalog (InMemoryRuleCatalog, PdoRuleCatalog,
     *                              CachedRuleCatalog::decorate() over either)
     * @throws InvalidArgumentException When the catalog does not implement IRuleStateCatalog
     */
    public function __construct(private readonly IRuleCatalog $catalog)
    {
        if (!$catalog instanceof IRuleStateCatalog) {
            throw new InvalidArgumentException(sprintf(
                'A CatalogRateLimitPolicyProvider needs a catalog implementing %s (a rule switched off told apart from a missing one), %s given.',
                IRuleStateCatalog::class,
                get_debug_type($catalog)
            ));
        }
    }

    /**
     * The policy $name with the limits and windows the catalog holds now.
     *
     * @param string $name Name of the policy
     * @param string $scope Operational scope of the rules in the catalog
     * @param list<CatalogRateLimitRule> $rules The rules of the policy
     * @param RateLimitStoreFailure $onStoreFailure What a decision is when the store fails
     * @param string|null $scenario Requested scenario; null = scope-global rules only
     * @param array<string, mixed> $filters Applicability filters of the catalog (`product_code`, `plan_code`, `reference_date`)
     * @throws RateLimitPolicyMissingException When a rule has no row of its type, active or switched off
     * @throws RateLimitConfigurationException When an active rule has no valid limit or window
     * @throws InvalidArgumentException When the policy is not valid (RateLimitPolicy) or an entry is not a CatalogRateLimitRule
     */
    public function policy(string $name, string $scope, array $rules, RateLimitStoreFailure $onStoreFailure, ?string $scenario = null, array $filters = []): RateLimitPolicy
    {
        $active = [];
        $inactive = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof CatalogRateLimitRule) {
                throw new InvalidArgumentException(sprintf('Rate limit policy "%s": every rule must be a %s, %s given.', $name, CatalogRateLimitRule::class, get_debug_type($rule)));
            }
            $state = RulePrecedence::findRuleState($this->catalog, $scope, $rule->ruleType, $scenario, $filters);
            if ($state->kind === RuleStateKind::Missing) {
                throw new RateLimitPolicyMissingException($name, $rule->name, $rule->ruleType, $scope, $scenario);
            }
            if ($state->kind === RuleStateKind::Inactive || $state->rule === null) {
                $inactive[] = $rule->name;
                continue;
            }
            $definition = $state->rule;
            $limit = $definition->getIntValue();
            if ($limit === null || $limit < 0) {
                throw new RateLimitConfigurationException(sprintf(
                    'Rate limit policy "%s": rule "%s" reads the limit from the integer value of rule "%s" (type "%s"), which is %s; it must be an integer of at least 0.',
                    $name,
                    $rule->name,
                    $definition->getCode(),
                    $rule->ruleType,
                    $limit === null ? 'empty' : (string) $limit
                ));
            }
            $window = $definition->getParameters()[self::WINDOW_PARAMETER] ?? null;
            if (!is_int($window) || $window < 1) {
                throw new RateLimitConfigurationException(sprintf(
                    'Rate limit policy "%s": rule "%s" reads the window from the parameter "%s" of rule "%s" (type "%s"), which is %s; it must be an integer of at least 1 (seconds).',
                    $name,
                    $rule->name,
                    self::WINDOW_PARAMETER,
                    $definition->getCode(),
                    $rule->ruleType,
                    $window === null ? 'missing' : (is_int($window) ? (string) $window : 'a ' . get_debug_type($window))
                ));
            }
            $active[] = new RateLimitRule($rule->name, $limit, $window, $rule->partition);
        }

        return new RateLimitPolicy($name, $active, $onStoreFailure, $inactive);
    }
}
