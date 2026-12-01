<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

/**
 * CatalogRateLimitRule - A Rule of a Policy Whose Limit and Window Live in the Rule Catalog
 *
 * What CatalogRateLimitPolicyProvider turns into a RateLimitRule (2.19.0, forward 069, D6): the stable `name` of the
 * rule (the key of its counter), the `ruleType` read from the catalog (the limit is the integer value of the rule of
 * that type, the window its parameter `window_seconds`) and the `partition` of the context. The code names the rule and
 * its partition; the numbers belong to the catalog, so a plan or a product can have limits of its own without code.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class CatalogRateLimitRule
{
    /**
     * @param string $name Stable name of the rule (1 to 120 characters, not blank)
     * @param string $ruleType Rule type of the catalog that holds its limit and window (1 to 120 characters, not blank)
     * @param string $partition Name of the value of the context that separates the counters (1 to 120 characters, not blank)
     * @throws \InvalidArgumentException When a name is blank or too long
     */
    public function __construct(
        public string $name,
        public string $ruleType,
        public string $partition
    ) {
        RateLimitRule::checkName('name of a catalog rate limit rule', $name);
        RateLimitRule::checkName(sprintf('rule type of catalog rate limit rule "%s"', $name), $ruleType);
        RateLimitRule::checkName(sprintf('partition of catalog rate limit rule "%s"', $name), $partition);
    }
}
