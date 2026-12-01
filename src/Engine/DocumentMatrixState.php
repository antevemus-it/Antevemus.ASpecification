<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IDocumentRuleDefinition;
use InvalidArgumentException;

/**
 * DocumentMatrixState - The Document Requirements of a Scope: Required, Switched Off or Not Configured
 *
 * The answer of IDocumentMatrixStateCatalog::findDocumentMatrixState() (2.18.0, forward 068, D2), immutable:
 * - `kind`: RuleStateKind::Active (`rules` is not empty), Inactive (no requirement applies, and a group or a requirement
 *   that would apply was switched off: a choice, nothing is required) or Missing (no requirement applies and nothing was
 *   switched off: no group, or only groups without requirements; a configuration gap);
 * - `rules`: exactly what IRuleCatalog::findDocumentRules() answers for the same scope and scenario, in its order;
 * - `inactiveGroups`: the codes of the groups that apply and are switched off, in byte order (strcmp), without repeats;
 * - `inactiveRequirements`: the keys (DocumentRequirementKey) of the requirements switched off inside the groups that
 *   apply and are on, ordered by group code, document type code and alternative set (none first), byte order, without
 *   repeats. A requirement of a group switched off is not listed: the group is what was switched off.
 *
 * Both lists are filled whatever the kind: an Active matrix may have a group switched off besides the ones that apply.
 * Unlike the state of a rule (RuleState), there is no generic level here: the requirements of every group that applies
 * add up, and switching one off is always a choice. The constructor keeps the four consistent and puts both lists in
 * their order, so that every catalog answers the same value.
 *
 * <code>
 * $state = $catalog->findDocumentMatrixState('person', 'pj');
 * match ($state->kind) {
 *     RuleStateKind::Active => $state->rules,                         // what findDocumentRules() answers
 *     RuleStateKind::Inactive => [],                                  // switched off: nothing is required
 *     RuleStateKind::Missing => throw new DomainException('...'),     // nothing configured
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
final readonly class DocumentMatrixState
{
    /** @var list<IDocumentRuleDefinition> What findDocumentRules() answers, in its order */
    public array $rules;

    /** @var list<string> The codes of the groups switched off, in byte order */
    public array $inactiveGroups;

    /** @var list<DocumentRequirementKey> The keys of the requirements switched off inside groups that are on, in order */
    public array $inactiveRequirements;

    /**
     * @param RuleStateKind $kind The state
     * @param list<IDocumentRuleDefinition> $rules What findDocumentRules() answers (Active if and only if not empty)
     * @param list<string> $inactiveGroups The codes of the groups that apply and are switched off (any order)
     * @param list<DocumentRequirementKey> $inactiveRequirements The keys of the requirements switched off inside groups that apply and are on (any order)
     * @throws InvalidArgumentException When an entry is of the wrong type, or the kind disagrees with the lists
     */
    public function __construct(
        public RuleStateKind $kind,
        array $rules = [],
        array $inactiveGroups = [],
        array $inactiveRequirements = []
    ) {
        $list = [];
        foreach ($rules as $rule) {
            if (!$rule instanceof IDocumentRuleDefinition) {
                throw new InvalidArgumentException(sprintf('The rules of a document matrix state must be document requirements, %s given.', get_debug_type($rule)));
            }
            $list[] = $rule;
        }
        $groups = [];
        foreach ($inactiveGroups as $code) {
            if (!is_string($code)) {
                throw new InvalidArgumentException(sprintf('The inactive groups of a document matrix state must be group codes, %s given.', get_debug_type($code)));
            }
            $groups[$code] = $code;
        }
        usort($groups, 'strcmp');   // usort() also renumbers the list
        $keys = [];
        foreach ($inactiveRequirements as $key) {
            if (!$key instanceof DocumentRequirementKey) {
                throw new InvalidArgumentException(sprintf('The inactive requirements of a document matrix state must be DocumentRequirementKey, %s given.', get_debug_type($key)));
            }
            $keys[$key->toString()] = $key;
        }
        usort($keys, self::compareKeys(...));

        $expected = match (true) {
            $list !== [] => RuleStateKind::Active,
            $groups !== [] || $keys !== [] => RuleStateKind::Inactive,
            default => RuleStateKind::Missing,
        };
        if ($kind !== $expected) {
            throw new InvalidArgumentException(sprintf(
                'A document matrix state %s must be %s: %s.',
                $kind->value,
                $expected->value,
                match ($expected) {
                    RuleStateKind::Active => 'a requirement applies',
                    RuleStateKind::Inactive => 'no requirement applies and something was switched off',
                    RuleStateKind::Missing => 'no requirement applies and nothing was switched off',
                }
            ));
        }
        $this->rules = $list;
        $this->inactiveGroups = $groups;
        $this->inactiveRequirements = $keys;
    }

    /** A requirement applies (`rules` is not empty). */
    public function isActive(): bool
    {
        return $this->kind === RuleStateKind::Active;
    }

    /** No requirement applies, and a group or a requirement that would apply was switched off. */
    public function isInactive(): bool
    {
        return $this->kind === RuleStateKind::Inactive;
    }

    /** No requirement applies and nothing was switched off: no group, or only groups without requirements. */
    public function isMissing(): bool
    {
        return $this->kind === RuleStateKind::Missing;
    }

    /** Group code, then document type code, then alternative set (none first), in byte order. */
    private static function compareKeys(DocumentRequirementKey $a, DocumentRequirementKey $b): int
    {
        return strcmp($a->groupCode, $b->groupCode)
            ?: strcmp($a->documentTypeCode, $b->documentTypeCode)
            ?: ($a->alternativeSetCode === null ? 0 : 1) <=> ($b->alternativeSetCode === null ? 0 : 1)
            ?: strcmp((string) $a->alternativeSetCode, (string) $b->alternativeSetCode);
    }
}
