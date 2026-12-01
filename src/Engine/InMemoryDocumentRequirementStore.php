<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IDocumentRequirementStore;
use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use Antevemus\ASpecification\Persistence\ITransactionManager;
use Antevemus\ASpecification\StateMachine\Persistence\InMemory\IInMemoryTransactional;
use Antevemus\ASpecification\StateMachine\Persistence\InMemory\InMemoryTransactionManager;
use InvalidArgumentException;

/**
 * InMemoryDocumentRequirementStore - The Document Matrix and Its History in Plain PHP Arrays
 *
 * The in-memory IDocumentRequirementStore (2.17.0, forward 067, D1), in the shape of InMemoryRuleCatalogStore: tests,
 * prototypes and applications that keep their matrix in configuration. Same contract as PdoDocumentRequirementStore:
 * the same battery runs against both with the same results (D9), down to the text and the hash of every photo.
 *
 * - Transactions: an InMemoryTransactionManager whose rollback restores the groups, the requirements and the history
 *   together (pass your own manager to share it with other in-memory stores)
 * - It keeps the description of a group (`description`, null by default): supportsGroupDescription() is true
 * - putGroup() and putRequirement() seed a row as a migration script would, in the values a database holds (`active`
 *   as 'Y'/'N' or a boolean), and record no history: a seeded row has none until it is adopted or changed through
 *   the editor. A column left out takes the default of the reference DDL (`version` 1, `active` 'Y', `sort_order` 0,
 *   `requirement_mode` all, NULL otherwise). A requirement names its group by code (GROUP_INPUT_COLUMNS and
 *   REQUIREMENT_INPUT_COLUMNS); it is read with the scope and the scenario its group has at the time of the read, as
 *   the join of PdoDocumentRequirementStore. removeGroup() deletes a group and its requirements (the ON DELETE
 *   CASCADE of the reference DDL), removeRequirement() one requirement, as a DELETE by hand would (the history stays).
 *   They exist to reproduce what happens outside the editor; the editor never calls them
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class InMemoryDocumentRequirementStore implements IDocumentRequirementStore, IInMemoryTransactional
{
    /** Columns putGroup() takes. */
    public const GROUP_INPUT_COLUMNS = ['active', 'code', 'description', 'scenario', 'scope', 'sort_order', 'version'];

    /** Columns putRequirement() takes (the group by its code). */
    public const REQUIREMENT_INPUT_COLUMNS = [
        'active', 'alternative_set_code', 'condition_expression', 'document_type_code', 'group_code',
        'requirement_mode', 'sort_order', 'version',
    ];

    /** @var array<string, array<string, mixed>> Canonical group rows by code */
    private array $groups = [];

    /** @var array<string, array<string, mixed>> Stored requirement columns (REQUIREMENT_INPUT_COLUMNS) by canonical key */
    private array $requirements = [];

    /** @var list<DocumentRequirementRevision> History in append order */
    private array $revisions = [];

    private readonly InMemoryTransactionManager $transactions;

    /**
     * @param InMemoryTransactionManager|null $transactions Manager to take part in (null = a manager of its own)
     */
    public function __construct(?InMemoryTransactionManager $transactions = null)
    {
        $this->transactions = ($transactions ?? new InMemoryTransactionManager())->addParticipant($this);
    }

    /**
     * Seeds (or replaces) the row of a group, as a script would: no history row is written.
     *
     * @param array<string, mixed> $row Values by canonical column (GROUP_INPUT_COLUMNS), as a database holds them
     * @return $this
     * @throws InvalidArgumentException When a column is unknown
     * @throws RuleCatalogStoreException When a value cannot be read
     */
    public function putGroup(array $row): self
    {
        self::assertColumns($row, self::GROUP_INPUT_COLUMNS, 'document requirement group');
        $canonical = DocumentRequirementSnapshot::fromStoredGroup($row + ['version' => 1, 'active' => 'Y', 'sort_order' => 0]);
        $this->groups[$canonical['code']] = $canonical;

        return $this;
    }

    /**
     * Seeds (or replaces) the row of a requirement under an existing group, as a script would: no history row is
     * written.
     *
     * @param array<string, mixed> $row Values by canonical column (REQUIREMENT_INPUT_COLUMNS), as a database holds them
     * @return $this
     * @throws InvalidArgumentException When a column is unknown, or the group does not exist (the foreign key)
     * @throws RuleCatalogStoreException When a value cannot be read
     */
    public function putRequirement(array $row): self
    {
        self::assertColumns($row, self::REQUIREMENT_INPUT_COLUMNS, 'document requirement');
        $group = $this->groups[(string) ($row['group_code'] ?? '')] ?? null;
        if ($group === null) {
            throw new InvalidArgumentException('A document requirement needs an existing group (the foreign key of the reference DDL).');
        }
        $stored = $row + ['version' => 1, 'active' => 'Y', 'sort_order' => 0, 'requirement_mode' => 'all'];
        $canonical = DocumentRequirementSnapshot::fromStoredRequirement($stored + ['scope' => $group['scope'], 'scenario' => $group['scenario']]);
        $this->requirements[DocumentRequirementKey::ofRow($canonical)->toString()] = self::own($canonical);

        return $this;
    }

    /**
     * Deletes a group and its requirements, as a DELETE by hand would (the ON DELETE CASCADE of the reference DDL):
     * the history stays.
     *
     * @return $this
     */
    public function removeGroup(string $code): self
    {
        unset($this->groups[$code]);
        foreach ($this->requirements as $key => $requirement) {
            if ($requirement['group_code'] === $code) {
                unset($this->requirements[$key]);
            }
        }

        return $this;
    }

    /**
     * Deletes a requirement, as a DELETE by hand would: its history stays.
     *
     * @return $this
     */
    public function removeRequirement(DocumentRequirementKey $key): self
    {
        unset($this->requirements[$key->toString()]);

        return $this;
    }

    /** {@inheritdoc} */
    public function assertReady(): void
    {
    }

    /**
     * {@inheritdoc}
     *
     * Always: the in-memory store keeps the description of a group (`description` of putGroup()).
     */
    public function supportsGroupDescription(): bool
    {
        return true;
    }

    /** {@inheritdoc} */
    public function findGroup(string $code): ?array
    {
        return $this->groups[$code] ?? null;
    }

    /** {@inheritdoc} */
    public function findGroups(): array
    {
        $groups = $this->groups;
        ksort($groups, SORT_STRING);

        return array_values($groups);
    }

    /** {@inheritdoc} */
    public function findRequirement(DocumentRequirementKey $key): ?array
    {
        $stored = $this->requirements[$key->toString()] ?? null;

        return $stored === null ? null : $this->joined($stored);
    }

    /** {@inheritdoc} */
    public function findRequirements(): array
    {
        $rows = [];
        foreach ($this->requirements as $key => $stored) {
            $row = $this->joined($stored);
            if ($row !== null) {
                $rows[$key] = $row;
            }
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    /** {@inheritdoc} */
    public function compareAndSetGroup(string $code, int $expectedVersion, array $changes): bool
    {
        $current = $this->groups[$code] ?? null;
        if ($current === null || $current['version'] !== $expectedVersion) {
            return false;
        }
        $changes = array_intersect_key($changes, array_flip(['active', 'description', 'scenario', 'scope', 'sort_order']));
        $this->groups[$code] = DocumentRequirementSnapshot::fromStoredGroup(['version' => $expectedVersion + 1] + $changes + $current);

        return true;
    }

    /** {@inheritdoc} */
    public function compareAndSetRequirement(DocumentRequirementKey $key, int $expectedVersion, array $changes): bool
    {
        $text = $key->toString();
        $stored = $this->requirements[$text] ?? null;
        $current = $stored === null ? null : $this->joined($stored);
        if ($current === null || $current['version'] !== $expectedVersion) {
            return false;
        }
        $changes = array_intersect_key($changes, array_flip(['active', 'condition_expression', 'requirement_mode', 'sort_order']));
        $this->requirements[$text] = self::own(DocumentRequirementSnapshot::fromStoredRequirement(['version' => $expectedVersion + 1] + $changes + $current));

        return true;
    }

    /** {@inheritdoc} */
    public function appendRevision(DocumentRequirementRevision $revision): bool
    {
        if ($this->findRevision($revision->entity, $revision->entityKey, $revision->version) !== null) {
            return false;
        }
        $this->revisions[] = $revision;

        return true;
    }

    /** {@inheritdoc} */
    public function findRevision(DocumentRequirementEntity $entity, string $entityKey, int $version): ?DocumentRequirementRevision
    {
        foreach ($this->revisions as $revision) {
            if ($revision->entity === $entity && $revision->entityKey === $entityKey && $revision->version === $version) {
                return $revision;
            }
        }

        return null;
    }

    /** {@inheritdoc} */
    public function lastRevisions(DocumentRequirementEntity $entity, ?string $entityKey = null): array
    {
        $last = [];
        foreach ($this->revisions as $revision) {
            if ($revision->entity !== $entity || ($entityKey !== null && $revision->entityKey !== $entityKey)) {
                continue;
            }
            if (!isset($last[$revision->entityKey]) || $revision->version > $last[$revision->entityKey]->version) {
                $last[$revision->entityKey] = $revision;
            }
        }
        ksort($last, SORT_STRING);

        return $last;
    }

    /** {@inheritdoc} */
    public function history(?DocumentRequirementEntity $entity = null, ?string $entityKey = null, int $limit = 50): array
    {
        if ($limit < 1) {
            throw new InvalidArgumentException(sprintf('The history limit must be at least 1, %d given.', $limit));
        }
        $rows = array_filter(
            $this->revisions,
            static fn(DocumentRequirementRevision $r): bool => $entity === null || ($r->entity === $entity && ($entityKey === null || $r->entityKey === $entityKey))
        );
        usort($rows, static fn(DocumentRequirementRevision $a, DocumentRequirementRevision $b): int => strcmp(PdoRuleCatalogStore::instantText($b->changedAt), PdoRuleCatalogStore::instantText($a->changedAt))
            ?: strcmp((string) $b->changeId, (string) $a->changeId));

        return array_slice($rows, 0, $limit);
    }

    /** {@inheritdoc} */
    public function getTransactionManager(): ITransactionManager
    {
        return $this->transactions;
    }

    /** {@inheritdoc} */
    public function exportState(): array
    {
        return [$this->groups, $this->requirements, $this->revisions];
    }

    /** {@inheritdoc} */
    public function importState(array $state): void
    {
        [$this->groups, $this->requirements, $this->revisions] = $state;
    }

    /**
     * The canonical row of stored requirement columns, with the scope and the scenario of its group; null when the
     * group is gone.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>|null
     */
    private function joined(array $stored): ?array
    {
        $group = $this->groups[$stored['group_code']] ?? null;
        if ($group === null) {
            return null;
        }

        return DocumentRequirementSnapshot::fromStoredRequirement($stored + ['scope' => $group['scope'], 'scenario' => $group['scenario']]);
    }

    /**
     * The columns of a canonical requirement row that the requirement table holds (without those of its group).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function own(array $row): array
    {
        return array_intersect_key($row, array_flip(self::REQUIREMENT_INPUT_COLUMNS));
    }

    /**
     * @param array<array-key, mixed> $row
     * @param list<string> $known
     * @throws InvalidArgumentException
     */
    private static function assertColumns(array $row, array $known, string $what): void
    {
        foreach (array_keys($row) as $column) {
            if (!in_array($column, $known, true)) {
                throw new InvalidArgumentException(sprintf('Unknown %s column "%s". Expected one of: %s.', $what, (string) $column, implode(', ', $known)));
            }
        }
    }
}
