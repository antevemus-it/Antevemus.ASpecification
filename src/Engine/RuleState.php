<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IRuleDefinition;
use InvalidArgumentException;

/**
 * RuleState - The State of a Rule of a Type: Active, Switched Off or Missing
 *
 * The answer of RulePrecedence::findRuleState() (2.17.0, forward 066, D2), immutable:
 * - `kind`: RuleStateKind::Active, Inactive or Missing;
 * - `rule`: the most specific active rule, exactly the one RulePrecedence::findRule() answers for the same
 *   arguments; null unless the kind is Active;
 * - `inactive`: when the kind is Inactive or Missing, the inactive candidates (the rules switched off that would
 *   apply: the scope or global, the scenario asked or none, the product and plan restrictions met, within their
 *   validity window), in the order of the precedence (RulePrecedence::compare()); always empty when the kind is
 *   Active, because findRuleState() then reads the catalog once and does not look for them. Since 2.18.0 (forward 068,
 *   D1) only a generic candidate (no plan and no product) makes the kind Inactive, but the list keeps every one, the
 *   specific ones included, also when the kind is Missing: what to switch on.
 *
 * The constructor keeps the three consistent: Active if and only if there is a rule, and then no inactive
 * candidate; every entry of `inactive` inactive, and Inactive only with at least one of them.
 *
 * <code>
 * $state = RulePrecedence::findRuleState($catalog, 'claim', 'claim_notice', 'vacant', ['plan_code' => 'GOLD']);
 * match ($state->kind) {
 *     RuleStateKind::Active => $state->rule->getIntValue(),     // the rule applies
 *     RuleStateKind::Inactive => null,                            // switched off: the check is off
 *     RuleStateKind::Missing => throw new DomainException('...'), // a configuration gap
 * };
 * </code>
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class RuleState
{
    /** @var list<IRuleDefinition> The inactive candidates, in the order of the precedence; empty when Active */
    public array $inactive;

    /**
     * @param RuleStateKind $kind The state
     * @param IRuleDefinition|null $rule The active rule (Active only)
     * @param list<IRuleDefinition> $inactive The inactive candidates, in the order of the precedence (none when Active)
     * @throws InvalidArgumentException When the kind, the rule and the inactive candidates disagree
     */
    public function __construct(
        public RuleStateKind $kind,
        public ?IRuleDefinition $rule = null,
        array $inactive = []
    ) {
        if (($kind === RuleStateKind::Active) !== ($rule !== null)) {
            throw new InvalidArgumentException(sprintf(
                'A rule state %s %s a rule.',
                $kind->value,
                $kind === RuleStateKind::Active ? 'needs' : 'cannot carry'
            ));
        }
        if ($rule !== null && !$rule->isActive()) {
            throw new InvalidArgumentException(sprintf('The rule of an active state must be active, rule "%s" is not.', $rule->getCode()));
        }
        $list = [];
        foreach ($inactive as $candidate) {
            if (!$candidate instanceof IRuleDefinition || $candidate->isActive()) {
                throw new InvalidArgumentException(sprintf(
                    'The inactive candidates of a rule state must be inactive rules, %s given.',
                    $candidate instanceof IRuleDefinition ? 'active rule "' . $candidate->getCode() . '"' : get_debug_type($candidate)
                ));
            }
            $list[] = $candidate;
        }
        if ($kind === RuleStateKind::Active && $list !== []) {
            throw new InvalidArgumentException('A rule state active carries no inactive candidate: they are looked for only when no rule applies.');
        }
        if ($kind === RuleStateKind::Inactive && $list === []) {
            throw new InvalidArgumentException('A rule state inactive needs at least one inactive candidate.');
        }
        $this->inactive = $list;
    }

    /** An active rule applies (`rule` is it). */
    public function isActive(): bool
    {
        return $this->kind === RuleStateKind::Active;
    }

    /** No active rule applies, and one that would was switched off. */
    public function isInactive(): bool
    {
        return $this->kind === RuleStateKind::Inactive;
    }

    /** No rule applies and none was switched off, or an active one is out of its validity window. */
    public function isMissing(): bool
    {
        return $this->kind === RuleStateKind::Missing;
    }
}
