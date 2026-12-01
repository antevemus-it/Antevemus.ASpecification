<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use InvalidArgumentException;

/**
 * DocumentRequirementDrift - A Row of the Document Matrix That Does Not Match Its History
 *
 * One answer of DocumentRequirementEditor::findDrift() (2.17.0, forward 067, D7), in the shape of RuleDrift: the
 * entity (a group or a requirement), its key in the history (the code of the group, the canonical text of the key of
 * the requirement), how the row departs from the history (RuleDriftKind: no history, version ahead, modified,
 * deleted), the version of the row (null when the row is gone) and the last version of the history (null when there
 * is none). The portable safety net of the audited path: a trigger that forbids writing the tables outside the editor
 * is a choice of the application.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class DocumentRequirementDrift
{
    /**
     * @param DocumentRequirementEntity $entity A group or a requirement
     * @param string $entityKey The code of the group, or the canonical key of the requirement
     * @param RuleDriftKind $kind How the row departs from the history
     * @param int|null $rowVersion Version of the current row (null = no row)
     * @param int|null $historyVersion Last version of the history (null = no history)
     */
    public function __construct(
        public DocumentRequirementEntity $entity,
        public string $entityKey,
        public RuleDriftKind $kind,
        public ?int $rowVersion,
        public ?int $historyVersion
    ) {
    }

    /**
     * The key of the requirement, or null for a group.
     *
     * @throws InvalidArgumentException When the key of a requirement is not a canonical key
     */
    public function key(): ?DocumentRequirementKey
    {
        return $this->entity === DocumentRequirementEntity::Requirement ? DocumentRequirementKey::fromString($this->entityKey) : null;
    }
}
