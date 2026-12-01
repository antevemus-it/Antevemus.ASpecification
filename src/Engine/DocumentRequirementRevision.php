<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * DocumentRequirementRevision - One Version of a Group or of a Requirement of the Document Matrix
 *
 * A row of `document_requirement_change` (2.17.0, forward 067, D6), in the shape of RuleRevision: the entity (a group
 * or a requirement), its key (the code of the group; the canonical text of the DocumentRequirementKey of the
 * requirement), the version, the full photo of the row after the change (DocumentRequirementSnapshot), its hash, the
 * kind of the change (RuleChangeKind: `baseline`, `update`, `activate`, `deactivate`; the matrix has no creation
 * through the editor), the canonical columns it changed (alphabetical, empty for a baseline), the reason, the origin,
 * the instant and the actor. "Version 3 of requirement RG of group rent_docs" is one revision.
 *
 * isIntact() computes the hash of the photo again and checks that the photo is of this entity, of this key and of
 * this version: false means the history row was edited by hand.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class DocumentRequirementRevision
{
    /**
     * @param DocumentRequirementEntity $entity A group or a requirement
     * @param string $entityKey The code of the group, or the canonical key of the requirement
     * @param int $version Version of the row this revision photographs
     * @param RuleChangeKind $kind What the revision records (Baseline, Update, Activate or Deactivate)
     * @param string $snapshot The photo (DocumentRequirementSnapshot::encode())
     * @param string $snapshotHash Its hash (`sha256:<64 hex>`)
     * @param list<string> $changedFields Canonical columns changed, alphabetical (empty for a baseline)
     * @param string $reason Why (normalized)
     * @param string $origin Where the change came from (DocumentRequirementEditor::ORIGIN_* or the application's text)
     * @param DateTimeImmutable $changedAt When (UTC)
     * @param string|null $changedBy Who (null = a script without a user)
     * @param string|null $changeId Key of the history row (a ULID)
     */
    public function __construct(
        public DocumentRequirementEntity $entity,
        public string $entityKey,
        public int $version,
        public RuleChangeKind $kind,
        public string $snapshot,
        public string $snapshotHash,
        public array $changedFields,
        public string $reason,
        public string $origin,
        public DateTimeImmutable $changedAt,
        public ?string $changedBy,
        public ?string $changeId = null
    ) {
    }

    /**
     * The revision of a canonical row: its key, photo and hash computed here.
     *
     * @param array<string, mixed> $row A canonical row (DocumentRequirementSnapshot::fromStored())
     * @param list<string> $changedFields
     * @throws RuleCatalogStoreException When the row cannot be photographed
     */
    public static function of(
        DocumentRequirementEntity $entity,
        array $row,
        RuleChangeKind $kind,
        array $changedFields,
        string $reason,
        string $origin,
        DateTimeImmutable $changedAt,
        ?string $changedBy,
        ?string $changeId = null
    ): self {
        $snapshot = DocumentRequirementSnapshot::encode($entity, $row);

        return new self(
            $entity,
            DocumentRequirementSnapshot::entityKey($entity, $row),
            (int) $row['version'],
            $kind,
            $snapshot,
            RuleSnapshot::hash($snapshot),
            $changedFields,
            $reason,
            $origin,
            $changedAt,
            $changedBy,
            $changeId
        );
    }

    /**
     * The canonical row of the photo.
     *
     * @return array<string, mixed>
     * @throws RuleCatalogStoreException When the photo is not the photo of a row of this entity
     */
    public function row(): array
    {
        return DocumentRequirementSnapshot::decode($this->entity, $this->snapshot);
    }

    /**
     * The key of the requirement, or null for a group.
     *
     * @throws InvalidArgumentException When the key of a requirement revision is not a canonical key
     */
    public function key(): ?DocumentRequirementKey
    {
        return $this->entity === DocumentRequirementEntity::Requirement ? DocumentRequirementKey::fromString($this->entityKey) : null;
    }

    /**
     * The requirement as it was in this version, as PdoRuleCatalog::findDocumentRules() reads it (active or not);
     * null for a group.
     *
     * @throws RuleCatalogStoreException When the photo is not the photo of a requirement
     */
    public function definition(): ?DocumentRuleDefinition
    {
        return $this->entity === DocumentRequirementEntity::Requirement ? DocumentRequirementSnapshot::definition($this->row()) : null;
    }

    /** True when the hash is the hash of the photo and the photo is of this entity, this key and this version. */
    public function isIntact(): bool
    {
        if (!hash_equals($this->snapshotHash, RuleSnapshot::hash($this->snapshot))) {
            return false;
        }
        try {
            $row = $this->row();

            return DocumentRequirementSnapshot::entityKey($this->entity, $row) === $this->entityKey && $row['version'] === $this->version;
        } catch (RuleCatalogStoreException) {
            return false;
        }
    }
}
