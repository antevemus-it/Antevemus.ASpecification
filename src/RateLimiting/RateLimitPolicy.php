<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use InvalidArgumentException;

/**
 * RateLimitPolicy - Named Rules, All of Them Applied (AND), and What to Do When the Store Fails
 *
 * A policy limits one operation (a login, a public page, the sending of a code, a paid lookup) wherever it comes from
 * (2.19.0, forward 069, D1): an operation is allowed only when every rule allows it. The policy carries:
 * - `name`: part of the key of every counter of the policy;
 * - `rules`: the rules that limit, applied together (AND), in the order given;
 * - `onStoreFailure`: Deny or Allow, required and without a default (RateLimitStoreFailure);
 * - `inactiveRules`: the names of rules switched off (a rule of the catalog in the state Inactive, D6): they do not
 *   limit, and every decision lists them, so that "switched off" is visible and never confused with "missing".
 *
 * Refused on construction: a blank name, no rule at all (active or switched off), a rule name given twice (among the
 * active and the switched off ones), an entry of the wrong type. A policy whose rules are all switched off is valid: it
 * allows everything and says why.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class RateLimitPolicy
{
    /** @var list<RateLimitRule> The rules that limit, in the order given */
    public array $rules;

    /** @var list<string> The names of the rules switched off, in the order given */
    public array $inactiveRules;

    /**
     * @param string $name Name of the policy (1 to 120 characters, not blank)
     * @param list<RateLimitRule> $rules The rules that limit (AND)
     * @param RateLimitStoreFailure $onStoreFailure What a decision is when the store fails
     * @param list<string> $inactiveRules Names of rules switched off (they do not limit)
     * @throws InvalidArgumentException When the policy is not valid (see the class)
     */
    public function __construct(
        public string $name,
        array $rules,
        public RateLimitStoreFailure $onStoreFailure,
        array $inactiveRules = []
    ) {
        RateLimitRule::checkName('name of a rate limit policy', $name);
        $names = [];
        $active = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof RateLimitRule) {
                throw new InvalidArgumentException(sprintf('Rate limit policy "%s": every rule must be a %s, %s given.', $name, RateLimitRule::class, get_debug_type($rule)));
            }
            $names[] = $rule->name;
            $active[] = $rule;
        }
        $inactive = [];
        foreach ($inactiveRules as $inactiveRule) {
            if (!is_string($inactiveRule)) {
                throw new InvalidArgumentException(sprintf('Rate limit policy "%s": every rule switched off is named by a string, %s given.', $name, get_debug_type($inactiveRule)));
            }
            RateLimitRule::checkName(sprintf('name of a rule switched off of rate limit policy "%s"', $name), $inactiveRule);
            $names[] = $inactiveRule;
            $inactive[] = $inactiveRule;
        }
        if ($names === []) {
            throw new InvalidArgumentException(sprintf('Rate limit policy "%s" has no rule.', $name));
        }
        $repeated = array_keys(array_filter(array_count_values($names), static fn(int $count): bool => $count > 1));
        if ($repeated !== []) {
            throw new InvalidArgumentException(sprintf('Rate limit policy "%s" names rule "%s" more than once.', $name, (string) $repeated[0]));
        }
        $this->rules = $active;
        $this->inactiveRules = $inactive;
    }

    /** The rule that limits under $name, or null (unknown, or switched off). */
    public function rule(string $name): ?RateLimitRule
    {
        foreach ($this->rules as $rule) {
            if ($rule->name === $name) {
                return $rule;
            }
        }

        return null;
    }

    /** Whether the rule $name is switched off in this policy. */
    public function isInactive(string $name): bool
    {
        return in_array($name, $this->inactiveRules, true);
    }
}
