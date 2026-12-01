<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting\Exceptions;

/**
 * RateLimitPolicyMissingException - A Rule of a Policy Has No Row in the Rule Catalog
 *
 * Thrown by CatalogRateLimitPolicyProvider when RulePrecedence::findRuleState() answers Missing for the rule type of a
 * rule of the policy (2.19.0, forward 069, D6): no rule of that type applies to the scope, the scenario and the filters,
 * and none was switched off on purpose. A configuration gap, not a choice, so there is no limit to apply and no default
 * in the code: the caller refuses the operation and logs it. A RateLimitConfigurationException, so one catch covers both.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RateLimitPolicyMissingException extends RateLimitConfigurationException
{
    /**
     * @param string $policy Name of the policy
     * @param string $rule Name of the rule of the policy
     * @param string $ruleType Rule type looked up in the catalog
     * @param string $scope Scope of the lookup
     * @param string|null $scenario Scenario of the lookup
     */
    public function __construct(
        private readonly string $policy,
        private readonly string $rule,
        private readonly string $ruleType,
        private readonly string $scope,
        private readonly ?string $scenario = null
    ) {
        parent::__construct(sprintf(
            'Rate limit policy "%s": rule "%s" has no rule of type "%s" in the catalog for scope "%s"%s, active or switched off; the operation must be refused.',
            $policy,
            $rule,
            $ruleType,
            $scope,
            $scenario === null || $scenario === '' ? '' : sprintf(' and scenario "%s"', $scenario)
        ));
    }

    /** Name of the policy. */
    public function getPolicy(): string
    {
        return $this->policy;
    }

    /** Name of the rule of the policy. */
    public function getRule(): string
    {
        return $this->rule;
    }

    /** Rule type looked up in the catalog. */
    public function getRuleType(): string
    {
        return $this->ruleType;
    }

    /** Scope of the lookup. */
    public function getScope(): string
    {
        return $this->scope;
    }

    /** Scenario of the lookup (null = scope-global). */
    public function getScenario(): ?string
    {
        return $this->scenario;
    }
}
