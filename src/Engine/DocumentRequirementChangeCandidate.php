<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

/**
 * DocumentRequirementChangeCandidate - A Change of the Document Matrix, as the Change Guard Sees It
 *
 * The candidate of the specification given to DocumentRequirementEditor::withChangeGuard() (2.17.0, forward 067, D7),
 * in the shape of RuleChangeCandidate: evaluated inside the transaction of the change, before anything is written. It
 * carries the entity (a group or a requirement), the kind of the change, the key (the code of the group, or the
 * canonical key of the requirement, with `key` its DocumentRequirementKey), the canonical row before and after (the
 * columns of DocumentRequirementSnapshot: a requirement carries the code, the scope and the scenario of its group), the
 * version it leaves and the one it makes, the columns it changes (alphabetical), who, from where and why. A guard reads
 * it as any candidate (`Spec::property('after.active', ...)`); `afterDefinition()` gives the requirement after the
 * change as the catalog reads it.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class DocumentRequirementChangeCandidate
{
    /**
     * @param DocumentRequirementEntity $entity A group or a requirement
     * @param RuleChangeKind $kind Update, Activate or Deactivate
     * @param string $entityKey The code of the group, or the canonical key of the requirement
     * @param DocumentRequirementKey|null $key The key of the requirement (null for a group)
     * @param array<string, mixed> $before The canonical row before the change
     * @param array<string, mixed> $after The canonical row after the change (its version is $toVersion)
     * @param int $fromVersion Version before the change
     * @param int $toVersion Version the change makes
     * @param list<string> $changedFields Canonical columns changed, alphabetical
     * @param string|int|null $actor Who (null = a script without a user)
     * @param string $origin Where the change comes from
     * @param string $reason Why (normalized)
     */
    public function __construct(
        public DocumentRequirementEntity $entity,
        public RuleChangeKind $kind,
        public string $entityKey,
        public ?DocumentRequirementKey $key,
        public array $before,
        public array $after,
        public int $fromVersion,
        public int $toVersion,
        public array $changedFields,
        public string|int|null $actor,
        public string $origin,
        public string $reason
    ) {
    }

    /** The requirement after the change, as PdoRuleCatalog::findDocumentRules() reads it; null for a group. */
    public function afterDefinition(): ?DocumentRuleDefinition
    {
        return $this->entity === DocumentRequirementEntity::Requirement ? DocumentRequirementSnapshot::definition($this->after) : null;
    }
}
