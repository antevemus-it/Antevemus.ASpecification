<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Contracts\Engine;

use Antevemus\ASpecification\Engine\DocumentRequirementEntity;
use Antevemus\ASpecification\Engine\DocumentRequirementKey;
use Antevemus\ASpecification\Engine\DocumentRequirementRevision;
use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use Antevemus\ASpecification\Persistence\ITransactionManager;

/**
 * IDocumentRequirementStore - Where the Rows and the History of the Document Matrix Are Written
 *
 * The persistence port of DocumentRequirementEditor (2.17.0, forward 067, D1), in the shape of IRuleCatalogStore,
 * which does not change: a store knows rows, not requirements. The reason policy, the change guard, the baseline and
 * the decision of what changed belong to the editor, which calls the write methods inside one transaction of
 * getTransactionManager(), so that a baseline, the change of the row and its history row commit or roll back
 * together.
 *
 * Rows travel in the canonical form of DocumentRequirementSnapshot (fromStoredGroup(), fromStoredRequirement()): a
 * requirement row carries the code, the scope and the scenario of its group, joined by the store; a requirement whose
 * group is gone is not read. The store converts them to and from its columns. The history is append-only: there is no
 * update nor delete of it. There is no insert nor delete of a group or a requirement either: the rows of the matrix
 * come by the application's migrations (D3).
 *
 * Implementations: InMemoryDocumentRequirementStore and PdoDocumentRequirementStore, which answer the same battery
 * with the same results (D9). Every method may throw RuleCatalogStoreException on a storage failure.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Contracts\Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IDocumentRequirementStore
{
    /**
     * Checks that the store has what the audited path needs (the `version` column of both tables of the matrix and
     * the history table), so that the editor refuses to work with a clear message instead of failing halfway (D8).
     *
     * @throws RuleCatalogStoreException When something is missing (the message points to the migration)
     */
    public function assertReady(): void;

    /**
     * True when the store keeps the description of a group (the `description` of the photo of a group, which
     * DocumentRequirementEditor::updateGroup() changes): always in memory; over PDO when the column map has
     * `group_description` (PdoRuleCatalog::COLUMNS_SINCE_2_17, the optional column of 2.17.0). Without it the photo keeps a null
     * description and the editor refuses to change it.
     */
    public function supportsGroupDescription(): bool;

    /**
     * The row of a group, active or not, in canonical form; null when there is none.
     *
     * @return array<string, mixed>|null
     * @throws RuleCatalogStoreException
     */
    public function findGroup(string $code): ?array;

    /**
     * Every group, active or not, in canonical form, by code (strcmp).
     *
     * @return list<array<string, mixed>>
     * @throws RuleCatalogStoreException
     */
    public function findGroups(): array;

    /**
     * The row of a requirement, active or not (its group active or not), in canonical form; null when there is none.
     *
     * @return array<string, mixed>|null
     * @throws RuleCatalogStoreException Also when more than one row has the key (a NULL alternative set code is not
     *                                   unique in most databases)
     */
    public function findRequirement(DocumentRequirementKey $key): ?array;

    /**
     * Every requirement whose group exists, active or not, in canonical form, by the canonical text of the key
     * (strcmp).
     *
     * @return list<array<string, mixed>>
     * @throws RuleCatalogStoreException Also when two rows have the same key
     */
    public function findRequirements(): array;

    /**
     * Compare-and-set of a group: writes $changes (canonical columns of the group, without `version` nor `code`;
     * `description` only when supportsGroupDescription()) and increments the version, only when the stored version
     * is $expectedVersion. True when exactly one row changed, false otherwise (no row, or another version: someone
     * else changed the group since it was read).
     *
     * @param array<string, mixed> $changes
     * @throws RuleCatalogStoreException
     */
    public function compareAndSetGroup(string $code, int $expectedVersion, array $changes): bool;

    /**
     * Compare-and-set of a requirement: writes $changes (its own canonical columns, without `version` nor a column of
     * the key or of the group) and increments the version, only when the stored version is $expectedVersion. True when
     * exactly one row changed, false otherwise.
     *
     * @param array<string, mixed> $changes
     * @throws RuleCatalogStoreException Also when more than one row has the key
     */
    public function compareAndSetRequirement(DocumentRequirementKey $key, int $expectedVersion, array $changes): bool;

    /**
     * Appends one history row. Returns false when the history already has a row for that entity, key and version
     * (also when another writer appended it concurrently); the row is then not written.
     *
     * @throws RuleCatalogStoreException
     */
    public function appendRevision(DocumentRequirementRevision $revision): bool;

    /**
     * The history row of one version of a group or a requirement, or null.
     *
     * @throws RuleCatalogStoreException
     */
    public function findRevision(DocumentRequirementEntity $entity, string $entityKey, int $version): ?DocumentRequirementRevision;

    /**
     * The history row of the last version of each group, or of each requirement (of one when $entityKey is given),
     * by key (strcmp).
     *
     * @return array<string, DocumentRequirementRevision>
     * @throws RuleCatalogStoreException
     */
    public function lastRevisions(DocumentRequirementEntity $entity, ?string $entityKey = null): array;

    /**
     * History rows, most recent first (instant, then key of the history row, descending), of the whole matrix, of one
     * entity kind, or of one group or requirement.
     *
     * @param DocumentRequirementEntity|null $entity Groups or requirements (null = both; $entityKey is then ignored)
     * @param string|null $entityKey The key of one (null = every one of the kind)
     * @param int $limit Maximum number of rows (>= 1)
     * @return list<DocumentRequirementRevision>
     * @throws RuleCatalogStoreException
     */
    public function history(?DocumentRequirementEntity $entity = null, ?string $entityKey = null, int $limit = 50): array;

    /** The unit of work the editor runs its writes in (shared with the application when it owns one). */
    public function getTransactionManager(): ITransactionManager;
}
