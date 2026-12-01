<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Contracts\Engine\IDocumentRequirementStore;
use Antevemus\ASpecification\Contracts\ISpecification;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementChangeRefusedException;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementDriftException;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementNotFoundException;
use Antevemus\ASpecification\Engine\Exceptions\InvalidConditionalExpressionException;
use Antevemus\ASpecification\Engine\Exceptions\InvalidRuleChangeReasonException;
use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use Antevemus\ASpecification\Engine\Exceptions\StaleRuleChangeException;
use Antevemus\ASpecification\Results\SpecificationResult;
use Antevemus\ASpecification\Util\UlidGenerator;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * DocumentRequirementEditor - Audited, Versioned Writes to the Document Requirement Matrix
 *
 * The write path of the document matrix (2.17.0, forward 067, D1 to D8), molded on RuleCatalogEditor (2.13.0, forward
 * 060): every change of a group (`document_requirement_group`) or of a requirement (`document_requirement`) makes a new
 * version of the row, with its full photo (DocumentRequirementSnapshot), its hash and the reason, in one transaction of
 * the store (IDocumentRequirementStore: PdoDocumentRequirementStore over the tables PdoRuleCatalog reads, or
 * InMemoryDocumentRequirementStore). "Version 3 of requirement RG of group rent_docs" is then one row of the history.
 *
 * Identity (D2): a group by its code; a requirement by its natural key, DocumentRequirementKey (the code of its group,
 * the document type and the alternative set), never by its numeric id, which a reload of the matrix by script does not
 * keep. In the history (`entity_key`) a group is its code and a requirement the canonical text of its key
 * (DocumentRequirementKey::toString(), `["rent_docs","RG",null]`).
 *
 * Writing (D3, D4), each in one transaction with its history row:
 * - setGroupActive($code, $active, ...), updateGroup($code, $changes, ...) for GROUP_COLUMNS (`description` and
 *   `sort_order`; the description only when the store keeps it, IDocumentRequirementStore::supportsGroupDescription(),
 *   trimmed, empty as null, at most DESCRIPTION_MAX_LENGTH characters), setRequirementActive($key, $active, ...) and
 *   updateRequirement($key, $changes, ...) for REQUIREMENT_COLUMNS (`requirement_mode`, `condition_expression`,
 *   `sort_order`). There is no creation nor deletion, and the columns that identify a row or set its reach
 *   (IDENTITY_COLUMNS: the code, the scope and the scenario of a group; the group, the document type and the
 *   alternative set of a requirement) are never changed: they come by a migration of the application, then adopt()
 * - a column outside the list, `active` given to an update, `version` given at all, or a value of the wrong type is an
 *   InvalidArgumentException whose message names the entity and the column and never repeats the value
 * - inside the transaction, before anything is written: a mode other than `all` needs an alternative set (the CHECK of
 *   the reference DDL, said before the database refuses it); a condition is trimmed, empty is null, at most 255
 *   characters, and must be a guard of the grammar the engine evaluates (DocumentLeafSpecification::parseGuard())
 * - compare-and-set of the version (D5): the version read inside the transaction, or the one the caller's screen read
 *   (`$expectedVersion`); another change committed in between, a change that leaves the row as it is and a row already
 *   in the requested state are StaleRuleChangeException, and nothing is written
 * - switching a group off writes no revision of its requirements: their photo does not change. The effective state of
 *   a requirement is its own AND the one of its group (PdoRuleCatalog::findDocumentRules() reads both)
 * - the reason, the origin and the actor follow RuleCatalogEditor (the same normalization, bounds and constants)
 * - a row without history (it existed before the migration, or its version was raised outside the editor) gets, in
 *   the same transaction and before the row of the change, a `baseline` revision with the photo of its current version
 *   (D7); adopt() writes those baselines without changing anything
 * - the change guard: withChangeGuard($specification) evaluates it over a DocumentRequirementChangeCandidate inside
 *   the transaction, before writing; not satisfied, or not evaluable, the change is refused
 *   (DocumentRequirementChangeRefusedException) and nothing is written, baseline included
 * - a row changed outside the editor at its version (RuleDriftKind::Modified) is not changed
 *   (DocumentRequirementDriftException); for a requirement this includes a change of the scope or the scenario of its
 *   group, which its photo carries
 *
 * Reading: currentGroup(), currentRequirement(), revision(), history() and findDrift() (every group and requirement
 * whose row is not the photo of the last version of its history).
 *
 * Exceptions shared with RuleCatalogEditor, whose meaning is the same: StaleRuleChangeException,
 * InvalidRuleChangeReasonException and RuleCatalogStoreException; getRuleCode() of any of them, and of the three of
 * the matrix (DocumentRequirementNotFoundException, DocumentRequirementDriftException,
 * DocumentRequirementChangeRefusedException), is the key of the group or requirement in the history.
 *
 * The store must have the `version` column of both tables and the history table (the additive migration 2.17.0 in the
 * header of resources/sql/rule_catalog.ansi.sql): every call checks it first
 * (IDocumentRequirementStore::assertReady()). Without the migration and without the editor nothing of the library
 * changes (D8).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class DocumentRequirementEditor
{
    /** Origin of a change made on a screen. */
    public const ORIGIN_UI = RuleCatalogEditor::ORIGIN_UI;

    /** Origin of a change made by a migration. */
    public const ORIGIN_MIGRATION = RuleCatalogEditor::ORIGIN_MIGRATION;

    /** Origin of a change made by a script or a job. */
    public const ORIGIN_SCRIPT = RuleCatalogEditor::ORIGIN_SCRIPT;

    /** Default minimum length of a reason, in characters. */
    public const DEFAULT_REASON_MIN = RuleCatalogEditor::DEFAULT_REASON_MIN;

    /** Default maximum length of a reason, in characters. */
    public const DEFAULT_REASON_MAX = RuleCatalogEditor::DEFAULT_REASON_MAX;

    /** Default number of history rows returned. */
    public const DEFAULT_HISTORY_LIMIT = RuleCatalogEditor::DEFAULT_HISTORY_LIMIT;

    /**
     * The columns updateGroup() changes (`active` through setGroupActive()); `description` only when the store keeps it
     * (IDocumentRequirementStore::supportsGroupDescription()).
     */
    public const GROUP_COLUMNS = ['description', 'sort_order'];

    /** The columns updateRequirement() changes (`active` through setRequirementActive()). */
    public const REQUIREMENT_COLUMNS = ['condition_expression', 'requirement_mode', 'sort_order'];

    /** The columns that identify a row of the matrix or set its reach: never changed by the editor (D3). */
    public const IDENTITY_COLUMNS = ['alternative_set_code', 'code', 'document_type_code', 'group_code', 'group_id', 'id', 'scenario', 'scope'];

    /** Longest condition, in characters (`condition_expression VARCHAR(255)`). */
    public const CONDITION_MAX_LENGTH = 255;

    /** Longest description of a group, in characters (`description VARCHAR(255)` of the migration 2.17.0 of the group). */
    public const DESCRIPTION_MAX_LENGTH = 255;

    private readonly Closure $clock;

    private ?ISpecification $guard = null;

    /**
     * @param IDocumentRequirementStore $store Where the rows and the history live
     * @param (Closure(): DateTimeInterface)|null $clock Instant of the changes (null = system clock)
     * @param int $reasonMinLength Minimum length of a reason, in characters (>= 1)
     * @param int $reasonMaxLength Maximum length of a reason, in characters (>= minimum)
     * @throws InvalidArgumentException When the reason bounds are not valid
     */
    public function __construct(
        private readonly IDocumentRequirementStore $store,
        ?Closure $clock = null,
        private readonly int $reasonMinLength = self::DEFAULT_REASON_MIN,
        private readonly int $reasonMaxLength = self::DEFAULT_REASON_MAX
    ) {
        if ($reasonMinLength < 1 || $reasonMaxLength < $reasonMinLength) {
            throw new InvalidArgumentException(sprintf(
                'Invalid reason bounds: minimum %d, maximum %d (the minimum must be at least 1 and not above the maximum).',
                $reasonMinLength,
                $reasonMaxLength
            ));
        }
        $this->clock = $clock ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /** Where the rows and the history live. */
    public function getStore(): IDocumentRequirementStore
    {
        return $this->store;
    }

    /**
     * A copy whose changes are evaluated by $guard (a specification over DocumentRequirementChangeCandidate) before
     * they are written; it replaces the guard of this instance, if any (compose several with and()). The original is
     * left untouched.
     */
    public function withChangeGuard(ISpecification $guard): static
    {
        $clone = clone $this;
        $clone->guard = $guard;

        return $clone;
    }

    /** The change guard, or null. */
    public function getChangeGuard(): ?ISpecification
    {
        return $this->guard;
    }

    /**
     * Switches a group on (true) or off (false): version N + 1 of the group. Its requirements keep their versions.
     *
     * @param string $code Code of the group
     * @param bool $active True to switch it on, false to switch it off
     * @param string $reason Why (normalized; between the minimum and the maximum length)
     * @param string|int|null $actor Who (null = a script without a user)
     * @param string $origin Where the change came from (ORIGIN_* or the application's text)
     * @param int|null $expectedVersion Version the caller read (null = the one read in the transaction)
     * @return DocumentRequirementRevision The new version
     * @throws InvalidArgumentException When the code or the origin is not valid
     * @throws InvalidRuleChangeReasonException When the reason is too short or too long
     * @throws DocumentRequirementNotFoundException When there is no group with the code
     * @throws StaleRuleChangeException When the version is not the expected one, or the group is already in that state
     * @throws DocumentRequirementDriftException When the row was changed outside the editor at its version
     * @throws DocumentRequirementChangeRefusedException When the change guard refuses it
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function setGroupActive(
        string $code,
        bool $active,
        string $reason,
        string|int|null $actor = null,
        string $origin = self::ORIGIN_UI,
        ?int $expectedVersion = null
    ): DocumentRequirementRevision {
        self::assertGroupCode($code);

        return $this->change(DocumentRequirementEntity::Group, $code, null, ['active' => $active], $active ? RuleChangeKind::Activate : RuleChangeKind::Deactivate, $reason, $actor, $origin, $expectedVersion);
    }

    /**
     * Changes columns of a group (GROUP_COLUMNS): the given columns merged over the current row make version N + 1.
     *
     * @param string $code Code of the group
     * @param array<string, mixed> $changes Columns to change (GROUP_COLUMNS): `description` (a text, or null; trimmed,
     *                                      empty is null) and `sort_order`
     * @param string $reason Why (normalized; between the minimum and the maximum length)
     * @param string|int|null $actor Who (null = a script without a user)
     * @param string $origin Where the change came from (ORIGIN_* or the application's text)
     * @param int|null $expectedVersion Version the caller read (null = the one read in the transaction)
     * @return DocumentRequirementRevision The new version
     * @throws InvalidArgumentException When a column, a value, the code or the origin is not valid, or `description`
     *                                  is given to a store that does not keep it
     * @throws InvalidRuleChangeReasonException When the reason is too short or too long
     * @throws DocumentRequirementNotFoundException When there is no group with the code
     * @throws StaleRuleChangeException When the version is not the expected one, or the change leaves the row as it is
     * @throws DocumentRequirementDriftException When the row was changed outside the editor at its version
     * @throws DocumentRequirementChangeRefusedException When the change guard refuses it
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function updateGroup(
        string $code,
        array $changes,
        string $reason,
        string|int|null $actor = null,
        string $origin = self::ORIGIN_UI,
        ?int $expectedVersion = null
    ): DocumentRequirementRevision {
        self::assertGroupCode($code);
        $values = $this->input(self::groupLabel($code), $changes, self::GROUP_COLUMNS, 'setGroupActive()', 'updateGroup()');

        return $this->change(DocumentRequirementEntity::Group, $code, null, $values, RuleChangeKind::Update, $reason, $actor, $origin, $expectedVersion);
    }

    /**
     * Switches a requirement on (true) or off (false): version N + 1 of the requirement.
     *
     * @param DocumentRequirementKey $key The requirement (group code, document type, alternative set)
     * @param bool $active True to switch it on, false to switch it off
     * @param string $reason Why (normalized; between the minimum and the maximum length)
     * @param string|int|null $actor Who (null = a script without a user)
     * @param string $origin Where the change came from (ORIGIN_* or the application's text)
     * @param int|null $expectedVersion Version the caller read (null = the one read in the transaction)
     * @return DocumentRequirementRevision The new version
     * @throws InvalidArgumentException When the key or the origin is not valid
     * @throws InvalidRuleChangeReasonException When the reason is too short or too long
     * @throws DocumentRequirementNotFoundException When there is no requirement with the key
     * @throws StaleRuleChangeException When the version is not the expected one, or the requirement is already in that state
     * @throws DocumentRequirementDriftException When the row was changed outside the editor at its version
     * @throws DocumentRequirementChangeRefusedException When the change guard refuses it
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function setRequirementActive(
        DocumentRequirementKey $key,
        bool $active,
        string $reason,
        string|int|null $actor = null,
        string $origin = self::ORIGIN_UI,
        ?int $expectedVersion = null
    ): DocumentRequirementRevision {
        $text = self::assertKey($key);

        return $this->change(DocumentRequirementEntity::Requirement, $text, $key, ['active' => $active], $active ? RuleChangeKind::Activate : RuleChangeKind::Deactivate, $reason, $actor, $origin, $expectedVersion);
    }

    /**
     * Changes columns of a requirement (REQUIREMENT_COLUMNS): the given columns merged over the current row make
     * version N + 1.
     *
     * @param DocumentRequirementKey $key The requirement (group code, document type, alternative set)
     * @param array<string, mixed> $changes Columns to change: `requirement_mode` (a DocumentRequirementMode or its
     *                                      value), `condition_expression` (a guard, or null), `sort_order`
     * @param string $reason Why (normalized; between the minimum and the maximum length)
     * @param string|int|null $actor Who (null = a script without a user)
     * @param string $origin Where the change came from (ORIGIN_* or the application's text)
     * @param int|null $expectedVersion Version the caller read (null = the one read in the transaction)
     * @return DocumentRequirementRevision The new version
     * @throws InvalidArgumentException When a column, a value, the key or the origin is not valid, a mode other than
     *                                  `all` has no alternative set, or the condition is not a guard of the grammar
     * @throws InvalidRuleChangeReasonException When the reason is too short or too long
     * @throws DocumentRequirementNotFoundException When there is no requirement with the key
     * @throws StaleRuleChangeException When the version is not the expected one, or the change leaves the row as it is
     * @throws DocumentRequirementDriftException When the row was changed outside the editor at its version
     * @throws DocumentRequirementChangeRefusedException When the change guard refuses it
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function updateRequirement(
        DocumentRequirementKey $key,
        array $changes,
        string $reason,
        string|int|null $actor = null,
        string $origin = self::ORIGIN_UI,
        ?int $expectedVersion = null
    ): DocumentRequirementRevision {
        $text = self::assertKey($key);
        $values = $this->input($key->label(), $changes, self::REQUIREMENT_COLUMNS, 'setRequirementActive()', 'updateRequirement()');

        return $this->change(DocumentRequirementEntity::Requirement, $text, $key, $values, RuleChangeKind::Update, $reason, $actor, $origin, $expectedVersion);
    }

    /**
     * Writes the baseline of every row of the matrix whose current version has no history row (it existed before the
     * migration, or its version was raised outside the editor), or of one group or one requirement; nothing else
     * changes (D7). A group given by its code is adopted alone, not its requirements.
     *
     * @param string|DocumentRequirementKey|null $of A group code, a requirement key, or null (every group, then every
     *                                               requirement)
     * @param string $reason Why (normalized; between the minimum and the maximum length)
     * @param string|int|null $actor Who (null = a script without a user)
     * @param string $origin Where the change came from (ORIGIN_* or the application's text)
     * @return list<DocumentRequirementRevision> The baselines written: groups by code, then requirements by key
     * @throws InvalidArgumentException When the code, the key or the origin is not valid
     * @throws InvalidRuleChangeReasonException When the reason is too short or too long
     * @throws DocumentRequirementNotFoundException When a code or a key is given and there is no such row
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function adopt(string|DocumentRequirementKey|null $of, string $reason, string|int|null $actor = null, string $origin = self::ORIGIN_MIGRATION): array
    {
        if (is_string($of)) {
            self::assertGroupCode($of);
        } elseif ($of !== null) {
            self::assertKey($of);
        }
        [$reason, $origin, $at, $by] = $this->prepare($reason, $origin, $actor);
        $this->store->assertReady();

        return $this->store->getTransactionManager()->transactional(function () use ($of, $reason, $origin, $at, $by): array {
            $targets = match (true) {
                $of === null => [
                    [DocumentRequirementEntity::Group, $this->store->findGroups(), null],
                    [DocumentRequirementEntity::Requirement, $this->store->findRequirements(), null],
                ],
                is_string($of) => [[DocumentRequirementEntity::Group, [$this->existing(DocumentRequirementEntity::Group, $of, null)], $of]],
                default => [[DocumentRequirementEntity::Requirement, [$this->existing(DocumentRequirementEntity::Requirement, $of->toString(), $of)], $of->toString()]],
            };
            $written = [];
            foreach ($targets as [$entity, $rows, $only]) {
                $last = $this->store->lastRevisions($entity, $only);
                foreach ($rows as $row) {
                    $entityKey = DocumentRequirementSnapshot::entityKey($entity, $row);
                    if (self::drift($entity, $row, $last[$entityKey] ?? null)?->needsBaseline() !== true) {
                        continue;
                    }
                    $baseline = $this->revisionOf($entity, $row, RuleChangeKind::Baseline, [], $reason, $origin, $at, $by);
                    if ($this->store->appendRevision($baseline)) {
                        $written[] = $baseline;
                    }
                }
            }

            return $written;
        });
    }

    /**
     * The last revision of a group (the photo of its last version through the editor), or null when it has no
     * history. findDrift() tells whether the row is still that photo.
     *
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function currentGroup(string $code): ?DocumentRequirementRevision
    {
        $this->store->assertReady();

        return $this->store->lastRevisions(DocumentRequirementEntity::Group, $code)[$code] ?? null;
    }

    /**
     * The last revision of a requirement, or null when it has no history.
     *
     * @throws InvalidArgumentException When a code of the key is not valid UTF-8
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function currentRequirement(DocumentRequirementKey $key): ?DocumentRequirementRevision
    {
        $this->store->assertReady();
        $text = $key->toString();

        return $this->store->lastRevisions(DocumentRequirementEntity::Requirement, $text)[$text] ?? null;
    }

    /**
     * One version of a group (by its code) or of a requirement (by its key), or null when the history has no row for
     * it.
     *
     * @throws InvalidArgumentException When a code of the key is not valid UTF-8
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function revision(string|DocumentRequirementKey $of, int $version): ?DocumentRequirementRevision
    {
        $this->store->assertReady();

        return is_string($of)
            ? $this->store->findRevision(DocumentRequirementEntity::Group, $of, $version)
            : $this->store->findRevision(DocumentRequirementEntity::Requirement, $of->toString(), $version);
    }

    /**
     * The history, most recent first: of one group (its code), of one requirement (its key), of every group or every
     * requirement (a DocumentRequirementEntity), or of the whole matrix (null). The history of a group does not
     * include the revisions of its requirements.
     *
     * @param string|DocumentRequirementKey|DocumentRequirementEntity|null $of What to list
     * @param int $limit Maximum number of rows (>= 1)
     * @return list<DocumentRequirementRevision>
     * @throws InvalidArgumentException When the limit is below 1, or a code of the key is not valid UTF-8
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function history(string|DocumentRequirementKey|DocumentRequirementEntity|null $of = null, int $limit = self::DEFAULT_HISTORY_LIMIT): array
    {
        $this->store->assertReady();

        return match (true) {
            $of === null => $this->store->history(null, null, $limit),
            $of instanceof DocumentRequirementEntity => $this->store->history($of, null, $limit),
            is_string($of) => $this->store->history(DocumentRequirementEntity::Group, $of, $limit),
            default => $this->store->history(DocumentRequirementEntity::Requirement, $of->toString(), $limit),
        };
    }

    /**
     * Every group and requirement (or one) whose row is not the photo of the last version of its history: no history,
     * a version above the history, a row changed at its version (for a requirement, also a change of the scope or the
     * scenario of its group), or a history without a row. Groups by code, then requirements by key.
     *
     * @param string|DocumentRequirementKey|null $of A group code, a requirement key, or null (the whole matrix and its
     *                                               history)
     * @return list<DocumentRequirementDrift>
     * @throws InvalidArgumentException When a code of the key is not valid UTF-8
     * @throws RuleCatalogStoreException When the store is not migrated or fails
     */
    public function findDrift(string|DocumentRequirementKey|null $of = null): array
    {
        $this->store->assertReady();
        if ($of === null) {
            return [
                ...$this->driftOf(DocumentRequirementEntity::Group, $this->store->findGroups(), null),
                ...$this->driftOf(DocumentRequirementEntity::Requirement, $this->store->findRequirements(), null),
            ];
        }
        if (is_string($of)) {
            $row = $this->store->findGroup($of);

            return $this->driftOf(DocumentRequirementEntity::Group, $row === null ? [] : [$row], $of);
        }
        $row = $this->store->findRequirement($of);

        return $this->driftOf(DocumentRequirementEntity::Requirement, $row === null ? [] : [$row], $of->toString());
    }

    /**
     * Normalizes a reason as RuleCatalogEditor::normalizeReason() (and FeatureFlags) does: whitespace runs collapsed
     * to one space, the ends trimmed, length checked. The message never repeats the reason.
     *
     * @throws InvalidRuleChangeReasonException When it is too short or too long
     */
    public function normalizeReason(string $reason): string
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', $reason));
        $length = mb_strlen($normalized);
        if ($length < $this->reasonMinLength) {
            throw new InvalidRuleChangeReasonException(sprintf('Give the reason of the change (at least %d characters).', $this->reasonMinLength));
        }
        if ($length > $this->reasonMaxLength) {
            throw new InvalidRuleChangeReasonException(sprintf('The reason is too long (at most %d characters).', $this->reasonMaxLength));
        }

        return $normalized;
    }

    /**
     * The shared path of the four writes: in one transaction, reads the row, checks the expected version and the
     * drift, validates the row after the change, refuses a no-op, evaluates the guard, compares and sets by version,
     * writes the baseline when the version has no photo, and appends the history row.
     *
     * @param array<string, mixed> $changes Canonical values
     */
    private function change(
        DocumentRequirementEntity $entity,
        string $entityKey,
        ?DocumentRequirementKey $key,
        array $changes,
        RuleChangeKind $kind,
        string $reason,
        string|int|null $actor,
        string $origin,
        ?int $expectedVersion
    ): DocumentRequirementRevision {
        [$reason, $origin, $at, $by] = $this->prepare($reason, $origin, $actor);
        $this->store->assertReady();
        $label = $key?->label() ?? self::groupLabel($entityKey);

        return $this->store->getTransactionManager()->transactional(function () use ($entity, $entityKey, $key, $label, $changes, $kind, $reason, $actor, $origin, $at, $by, $expectedVersion): DocumentRequirementRevision {
            $before = $this->existing($entity, $entityKey, $key);
            $version = $before['version'];
            if ($expectedVersion !== null && $expectedVersion !== $version) {
                throw new StaleRuleChangeException(sprintf('%s changed since it was read (version %d, now %d): reload and try again.', $label, $expectedVersion, $version), $entityKey);
            }
            $last = $this->store->lastRevisions($entity, $entityKey)[$entityKey] ?? null;
            $drift = self::drift($entity, $before, $last);
            if ($drift === RuleDriftKind::Modified) {
                throw new DocumentRequirementDriftException(
                    // drift() answers Modified only for a row with history: $last is not null here
                    new DocumentRequirementDrift($entity, $entityKey, $drift, $version, $last->version),
                    sprintf('%s was changed outside the editor: its row (version %d) is not the photo of version %d of its history. Raise its version by hand to record that change, then change it here.', $label, $version, $last->version)
                );
            }
            $after = $changes + $before;
            $after['version'] = $version + 1;
            if ($entity === DocumentRequirementEntity::Requirement) {
                self::assertRequirement($label, $after, $changes);
            }
            $changed = array_values(array_filter(
                DocumentRequirementSnapshot::columns($entity),
                static fn(string $c): bool => $c !== 'version' && $after[$c] !== $before[$c]
            ));
            if ($changed === []) {
                throw new StaleRuleChangeException(match ($kind) {
                    RuleChangeKind::Activate => sprintf('%s is already active (version %d): reload and try again.', $label, $version),
                    RuleChangeKind::Deactivate => sprintf('%s is already inactive (version %d): reload and try again.', $label, $version),
                    default => sprintf('%s: the change leaves the row as it is (version %d): nothing to record.', $label, $version),
                }, $entityKey);
            }
            $this->evaluateGuard($label, new DocumentRequirementChangeCandidate($entity, $kind, $entityKey, $key, $before, $after, $version, $version + 1, $changed, $actor, $origin, $reason));
            $values = array_intersect_key($after, array_flip($changed));
            $set = $key === null
                ? $this->store->compareAndSetGroup($entityKey, $version, $values)
                : $this->store->compareAndSetRequirement($key, $version, $values);
            if (!$set) {
                throw new StaleRuleChangeException(sprintf('%s changed since it was read (version %d): reload and try again.', $label, $version), $entityKey);
            }
            if ($drift !== null) {
                // The version that was changed had no photo: its baseline goes before the row of the change
                $this->store->appendRevision($this->revisionOf($entity, $before, RuleChangeKind::Baseline, [], $reason, $origin, $at, $by));
            }

            return $this->record($entity, $this->stored($entity, $entityKey, $key, $label), $kind, $changed, $reason, $origin, $at, $by);
        });
    }

    /**
     * The drift of rows of one entity, with the history rows that have no row left (Deleted), by key.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<DocumentRequirementDrift>
     */
    private function driftOf(DocumentRequirementEntity $entity, array $rows, ?string $only): array
    {
        $last = $this->store->lastRevisions($entity, $only);
        $drifts = [];
        foreach ($rows as $row) {
            $entityKey = DocumentRequirementSnapshot::entityKey($entity, $row);
            $kind = self::drift($entity, $row, $last[$entityKey] ?? null);
            if ($kind !== null) {
                $drifts[$entityKey] = new DocumentRequirementDrift($entity, $entityKey, $kind, $row['version'], ($last[$entityKey] ?? null)?->version);
            }
            unset($last[$entityKey]);
        }
        foreach ($last as $missing => $revision) {
            $drifts[$missing] = new DocumentRequirementDrift($entity, (string) $missing, RuleDriftKind::Deleted, null, $revision->version);
        }
        ksort($drifts, SORT_STRING);

        return array_values($drifts);
    }

    /**
     * How a row departs from the last revision of its entity, or null when it is its photo.
     *
     * @param array<string, mixed> $row Canonical row
     */
    private static function drift(DocumentRequirementEntity $entity, array $row, ?DocumentRequirementRevision $last): ?RuleDriftKind
    {
        if ($last === null) {
            return RuleDriftKind::NoHistory;
        }
        if ($row['version'] > $last->version) {
            return RuleDriftKind::VersionAhead;
        }
        if ($row['version'] === $last->version && hash_equals($last->snapshotHash, RuleSnapshot::hash(DocumentRequirementSnapshot::encode($entity, $row)))) {
            return null;
        }

        return RuleDriftKind::Modified;
    }

    /**
     * The checks of a requirement after the change that the row decides (D4): a mode other than `all` needs an
     * alternative set; a condition given must be a guard of the grammar of the engine.
     *
     * @param array<string, mixed> $after The canonical row after the change
     * @param array<string, mixed> $changes The columns given
     * @throws InvalidArgumentException
     */
    private static function assertRequirement(string $label, array $after, array $changes): void
    {
        if (array_key_exists('requirement_mode', $changes) && $after['requirement_mode'] !== DocumentRequirementMode::ALL->value
            && ($after['alternative_set_code'] === null || trim($after['alternative_set_code']) === '')) {
            throw new InvalidArgumentException(sprintf(
                '%s: a requirement_mode other than all needs an alternative_set_code, which this requirement does not have (the alternative set is part of its key: it comes by a migration).',
                $label
            ));
        }
        if (array_key_exists('condition_expression', $changes) && $after['condition_expression'] !== null) {
            try {
                DocumentLeafSpecification::parseGuard(DocumentRequirementSnapshot::definition($after));
            } catch (InvalidConditionalExpressionException) {
                // The exception of the grammar repeats the expression: it is not chained
                throw new InvalidArgumentException(sprintf(
                    '%s: column condition_expression is not a guard the engine evaluates (expected <property>=<value>, <property><><value> or <property>!=<value>).',
                    $label
                ));
            }
        }
    }

    /**
     * Appends the history row of a version just written.
     *
     * @param array<string, mixed> $row The row read back after the write
     * @param list<string> $changed
     * @throws RuleCatalogStoreException When the history already has that version
     */
    private function record(DocumentRequirementEntity $entity, array $row, RuleChangeKind $kind, array $changed, string $reason, string $origin, DateTimeImmutable $at, ?string $by): DocumentRequirementRevision
    {
        $revision = $this->revisionOf($entity, $row, $kind, $changed, $reason, $origin, $at, $by);
        if (!$this->store->appendRevision($revision)) {
            throw new RuleCatalogStoreException(sprintf('The history of %s %s already has a version %d: it was written outside the editor.', $entity->value, $revision->entityKey, $revision->version), $revision->entityKey);
        }

        return $revision;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $changed
     */
    private function revisionOf(DocumentRequirementEntity $entity, array $row, RuleChangeKind $kind, array $changed, string $reason, string $origin, DateTimeImmutable $at, ?string $by): DocumentRequirementRevision
    {
        return DocumentRequirementRevision::of($entity, $row, $kind, $changed, $reason, $origin, $at, $by, UlidGenerator::shared()->generate());
    }

    /**
     * @return array<string, mixed>
     * @throws DocumentRequirementNotFoundException
     */
    private function existing(DocumentRequirementEntity $entity, string $entityKey, ?DocumentRequirementKey $key): array
    {
        if ($key === null) {
            return $this->store->findGroup($entityKey)
                ?? throw new DocumentRequirementNotFoundException(sprintf('There is no document requirement group "%s" (active or not).', $entityKey), $entityKey);
        }

        return $this->store->findRequirement($key)
            ?? throw new DocumentRequirementNotFoundException(sprintf('%s is not in the document matrix (active or not, under an existing group).', $key->label()), $entityKey);
    }

    /**
     * @return array<string, mixed>
     * @throws RuleCatalogStoreException
     */
    private function stored(DocumentRequirementEntity $entity, string $entityKey, ?DocumentRequirementKey $key, string $label): array
    {
        $row = $key === null ? $this->store->findGroup($entityKey) : $this->store->findRequirement($key);

        return $row ?? throw new RuleCatalogStoreException(sprintf('%s disappeared after its change.', $label), $entityKey);
    }

    /**
     * Evaluates the change guard, when there is one.
     *
     * @throws DocumentRequirementChangeRefusedException When it is not satisfied or cannot be evaluated
     */
    private function evaluateGuard(string $label, DocumentRequirementChangeCandidate $candidate): void
    {
        if ($this->guard === null) {
            return;
        }
        $versions = sprintf('version %d to %d', $candidate->fromVersion, $candidate->toVersion);
        try {
            $result = $this->guard->evaluate($candidate);
        } catch (Throwable $e) {
            throw new DocumentRequirementChangeRefusedException(
                $candidate,
                SpecificationResult::error($e, 'DocumentRequirementChangeGuard'),
                sprintf('The change of %s (%s) was refused: the change guard could not be evaluated.', $label, $versions),
                $e
            );
        }
        if ($result->isSatisfied) {
            return;
        }
        $codes = $result->getCodes();
        throw new DocumentRequirementChangeRefusedException(
            $candidate,
            $result,
            $result->isError
                ? sprintf('The change of %s (%s) was refused: the change guard could not be evaluated.', $label, $versions)
                : sprintf('The change of %s (%s) was refused by the change guard%s.', $label, $versions, $codes === [] ? '' : ': ' . implode(', ', $codes)),
            $result->exception
        );
    }

    /**
     * The canonical values of the columns given by the caller.
     *
     * @param array<array-key, mixed> $changes
     * @param list<string> $editable
     * @return array<string, mixed>
     * @throws InvalidArgumentException
     */
    private function input(string $label, array $changes, array $editable, string $activeMethod, string $method): array
    {
        $canonical = [];
        foreach ($changes as $column => $value) {
            $column = (string) $column;
            if ($column === 'version') {
                throw new InvalidArgumentException(sprintf('%s: the version is kept by the editor (pass expectedVersion to change the version a screen read).', $label));
            }
            if ($column === 'active') {
                throw new InvalidArgumentException(sprintf('%s: column active is changed by %s, not by %s.', $label, $activeMethod, $method));
            }
            if (in_array($column, self::IDENTITY_COLUMNS, true)) {
                throw new InvalidArgumentException(sprintf(
                    '%s: column %s identifies the row or sets its reach and is not changed by the editor (change it by a migration of the application, then adopt()).',
                    $label,
                    $column
                ));
            }
            if (!in_array($column, $editable, true)) {
                throw new InvalidArgumentException(sprintf('%s: column "%s" is not changed by %s. Expected one of: %s.', $label, $column, $method, implode(', ', $editable)));
            }
            if ($column === 'description' && !$this->store->supportsGroupDescription()) {
                throw new InvalidArgumentException(sprintf(
                    '%s: column description is not kept by this store: the description of a group is not mapped (map group_description, as PdoRuleCatalog::COLUMNS_SINCE_2_17 does, after the migration 2.17.0 of the description of a group).',
                    $label
                ));
            }
            $canonical[$column] = self::inputValue($label, $column, $value);
        }

        return $canonical;
    }

    /**
     * The canonical value of one column given by the caller.
     *
     * @throws InvalidArgumentException When it is not of the type of the column
     */
    private static function inputValue(string $label, string $column, mixed $value): mixed
    {
        $invalid = static fn(string $expected): InvalidArgumentException => new InvalidArgumentException(
            sprintf('%s: column %s needs %s.', $label, $column, $expected)
        );

        switch ($column) {
            case 'sort_order':
                if (is_int($value)) {
                    return $value;
                }

                return is_string($value) && preg_match('/^-?\d+$/D', $value) === 1 ? (int) $value : throw $invalid('an integer');
            case 'requirement_mode':
                if ($value instanceof DocumentRequirementMode) {
                    return $value->value;
                }

                return (is_string($value) ? DocumentRequirementMode::tryFrom(strtolower(trim($value)))?->value : null)
                    ?? throw $invalid('all, any or one_of_set (a DocumentRequirementMode or its value)');
            default: // condition_expression, description: a text trimmed, empty as null
                if ($value === null) {
                    return null;
                }
                if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
                    throw $invalid('a text in UTF-8 or null');
                }
                $trimmed = trim($value);
                $max = $column === 'description' ? self::DESCRIPTION_MAX_LENGTH : self::CONDITION_MAX_LENGTH;
                if (mb_strlen($trimmed) > $max) {
                    throw new InvalidArgumentException(sprintf('%s: column %s is too long (at most %d characters).', $label, $column, $max));
                }

                return $trimmed === '' ? null : $trimmed;
        }
    }

    /**
     * @throws InvalidArgumentException When the code is not a non-empty text without surrounding spaces
     */
    private static function assertGroupCode(string $code): void
    {
        if ($code === '' || trim($code) !== $code) {
            throw new InvalidArgumentException('The code of a document requirement group needs a non-empty text without surrounding spaces.');
        }
    }

    /**
     * The canonical text of a key given by the caller.
     *
     * @throws InvalidArgumentException When a code is empty or has surrounding spaces, or the key is too long or not UTF-8
     */
    private static function assertKey(DocumentRequirementKey $key): string
    {
        foreach ([$key->groupCode, $key->documentTypeCode, $key->alternativeSetCode ?? 'none'] as $code) {
            if ($code === '' || trim($code) !== $code) {
                throw new InvalidArgumentException('The key of a document requirement needs a group code, a document type code and an alternative set code (or null) that are non-empty texts without surrounding spaces.');
            }
        }
        $text = $key->toString();
        if (mb_strlen($text) > DocumentRequirementKey::MAX_LENGTH) {
            throw new InvalidArgumentException(sprintf('The key of a document requirement is longer than %d characters in its canonical text.', DocumentRequirementKey::MAX_LENGTH));
        }

        return $text;
    }

    private static function groupLabel(string $code): string
    {
        return sprintf('Document requirement group "%s"', $code);
    }

    /**
     * The normalized reason and origin, the instant (UTC) and the actor as text.
     *
     * @return array{0: string, 1: string, 2: DateTimeImmutable, 3: string|null}
     * @throws InvalidRuleChangeReasonException
     * @throws InvalidArgumentException When the origin is empty
     */
    private function prepare(string $reason, string $origin, string|int|null $actor): array
    {
        $reason = $this->normalizeReason($reason);
        $origin = trim($origin);
        if ($origin === '') {
            throw new InvalidArgumentException('The origin of a change cannot be empty.');
        }
        $at = DateTimeImmutable::createFromInterface(($this->clock)())->setTimezone(new DateTimeZone('UTC'));

        return [$reason, $origin, $at, $actor === null ? null : (string) $actor];
    }
}
