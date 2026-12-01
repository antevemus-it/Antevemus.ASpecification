# Audited Changes to the Document Matrix: Groups, Requirements and Their History

### 25.4. Versions of Groups and Requirements (Module 52)

Since v2.17.0 the document requirement matrix that `PdoRuleCatalog::findDocumentRules()` reads has the same audited write path as the rules ([Audited changes](audited-changes.md), example 25): `DocumentRequirementEditor`. Every change of a group (`document_requirement_group`) or of a requirement (`document_requirement`) makes a new **version** of the row, with its full **photo**, the hash of that photo and the **reason**, in one transaction. "Version 2 of requirement RG of group rent_docs" is then one row of the history, citable as it was when it applied.

```php
use Antevemus\ASpecification\Engine\DocumentRequirementEditor;
use Antevemus\ASpecification\Engine\DocumentRequirementKey;
use Antevemus\ASpecification\Engine\Exceptions\StaleRuleChangeException;
use Antevemus\ASpecification\Engine\PdoDocumentRequirementStore;
use Antevemus\ASpecification\Engine\PdoRuleCatalog;

// $pdo: the tables of resources/sql/rule_catalog.ansi.sql, after the migration 2.17.0 of its header;
// the group rent_docs (scope contract) requires RG, and CPF or CNH (any of the alternative set identity)
$catalog = new PdoRuleCatalog($pdo);
$editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $catalog));

$rg = new DocumentRequirementKey('rent_docs', 'RG');
$v2 = $editor->updateRequirement($rg, ['condition_expression' => 'person_type=individual'], 'RG only for individuals', actor: 'ana');

$r1 = $v2->version;                                                       // 2: version 1 is the baseline written first
$r2 = $v2->changedFields;                                                 // ['condition_expression']
$r3 = $editor->revision($rg, 1)?->definition()?->getConditionExpression(); // null: version 1 as it was
$r4 = $v2->entityKey;                                                     // '["rent_docs","RG",null]'

$editor->setGroupActive('rent_docs', false, 'Matrix under review by the legal team', actor: 'bia');
$r5 = count($editor->history($rg));               // 2: switching the group off wrote no revision of RG
$r6 = $catalog->findDocumentRules('contract');    // []: the group is off, so are its requirements

try {
    $editor->updateRequirement($rg, ['sort_order' => 5], 'A screen opened before the last change', expectedVersion: 1);
} catch (StaleRuleChangeException $e) {
    $r7 = $e->getMessage(); // Document requirement "RG" of group "rent_docs" changed since it was read (version 1, now 2): reload and try again.
}
```

- **The migration** is additive and optional, in the header of `resources/sql/rule_catalog.ansi.sql`, independent of the one of 2.13.0: `ALTER TABLE document_requirement_group ADD COLUMN version INTEGER DEFAULT 1 NOT NULL CHECK (version >= 1)`, the same on `document_requirement`, and `CREATE TABLE IF NOT EXISTS document_requirement_change (...)`. Without it nothing of the library changes: `PdoRuleCatalog` reads the matrix with the same SQL as before, and the editor refuses to work with a message that points to that header (it checks before each call). `PdoDocumentRequirementStore::forCatalog()` writes the tables and the columns that catalog reads, under the same column map (the Portuguese names of 1.6.x included); `InMemoryDocumentRequirementStore` is the same contract in memory.
- **Identity.** A group is its code. A requirement is its natural key, `DocumentRequirementKey`: the code of its group, the document type and the alternative set (null when it has none), the unique key of the reference DDL with the code of the group in place of `group_id`. The numeric id is never the identity: a reload of the matrix by script does not keep it. In the history a requirement is the canonical text of its key, the JSON array `["rent_docs","RG",null]` (`toString()`, read back by `fromString()`); the form is a contract. A NULL alternative set is not unique in most databases: a key held by two rows is refused, never written.
- **Writing.** `setGroupActive($code, $active, $reason)`, `updateGroup($code, $changes, $reason)` for the description and the order of the group (`description`, `sort_order`), `setRequirementActive($key, $active, $reason)` and `updateRequirement($key, $changes, $reason)` for `requirement_mode`, `condition_expression` and `sort_order`. There is no creation nor deletion, and the columns that identify a row or set its reach (the code, the scope and the scenario of a group; the group, the document type and the alternative set of a requirement) are never changed: they come by a migration of the application, then `adopt()`. Any other column, `active` given to an update or a value of the wrong type is an `InvalidArgumentException` that names the row and the column and never repeats the value.
- **Checked before writing**, inside the transaction: a mode other than `all` needs an alternative set (the `CHECK` of the DDL, said before the database refuses it); a condition is trimmed, empty is null, at most 255 characters, and must be a guard the engine evaluates (`<property>=<value>`, `<property><><value>`, `<property>!=<value>`: the grammar of `DocumentLeafSpecification`). A change that leaves the row as it is, and a row already in the requested state, are `StaleRuleChangeException`.
- **Compare-and-set of the version.** Every change is `UPDATE ... SET ..., version = version + 1 WHERE ... AND version = ?`: of two changes of the same version, one wins and the other gets `StaleRuleChangeException`. `expectedVersion` is the version the screen showed (null = the one read in the transaction).
- **A group and its requirements.** The effective state of a requirement is its own AND the one of its group, as the catalog reads it. Switching a group off is a version of the group only: the photo of its requirements does not change, so no revision of them is written.
- **The photo** (`DocumentRequirementSnapshot`) is the JSON of every column of the row, `version` and `active` included, keys in alphabetical order, null written; the photo of a requirement also carries the code, the scope and the scenario of its group, so that a revision reads on its own. The photo of a group always has a `description` key: the description of the group when the store keeps it, null otherwise (below). The hash is `sha256:` and 64 hexadecimal digits, the same in every database and in memory; changing the form is a MAJOR change. `DocumentRequirementRevision::isIntact()` computes the hash again, and `definition()` gives the requirement of that version as the catalog reads it.
- **The description of a group** is the optional column of the same release (`ALTER TABLE document_requirement_group ADD COLUMN description VARCHAR(255)` in the header of the DDL; read by the catalog with `PdoRuleCatalog::COLUMNS_SINCE_2_17`, which maps the canonical `group_description` to it). The store keeps it when its column map has `group_description`: `forCatalog()` takes it from a catalog built with `COLUMNS_SINCE_2_17` (`supportsGroupDescription()`; the in-memory store always keeps it). Then `updateGroup($code, ['description' => ...])` trims it, an empty one is null, and it has at most 255 characters (`DESCRIPTION_MAX_LENGTH`); the message of a refusal never repeats it. Without the mapping the photo keeps a null description and `updateGroup()` refuses `description` with a message that says the mapping is absent.
- **Mapping the description after the history exists.** The photos written without the mapping have a null description. Once the store maps it, a group that already has a description is not the photo of its version: `findDrift()` shows it as `modified`, and the editor refuses to change it until its version is raised. The way out, with nothing more than the existing API: raise by hand the version of those groups (`UPDATE document_requirement_group SET version = version + 1 WHERE description IS NOT NULL`), then `adopt(null, ...)` writes the baseline of each one with its description. Groups without a description, and every requirement (whose photo does not carry the description of its group), are not affected.
- **Shared with the rule editor:** the reason (10 to 1000 characters, whitespace collapsed), the origin (`ORIGIN_UI`, `ORIGIN_MIGRATION`, `ORIGIN_SCRIPT` or the application's own), the actor, and three exceptions with the same meaning, `StaleRuleChangeException`, `InvalidRuleChangeReasonException` and `RuleCatalogStoreException` (the operation and the SQLSTATE; the driver message stays in the previous exception). `getRuleCode()` of any exception of the matrix is the key of the group or requirement in the history.
- **History.** `currentGroup($code)`, `currentRequirement($key)`, `revision($codeOrKey, $version)` and `history()`: of one group (its code), of one requirement (its key), of every group or every requirement (`DocumentRequirementEntity::Group`, `::Requirement`), or of the whole matrix (null), most recent first. The history of a group does not include the revisions of its requirements.

### 25.5. Rows That Existed Before, Changes Made by Hand and a Change Guard

A row of the matrix that existed before the migration has version 1 and no history. Its first change through the editor writes, in the same transaction and before the row of the change, a `baseline` revision with the photo of its current version; `adopt()` writes those baselines without changing anything. `findDrift()` lists every group and requirement whose row is not the photo of the last version of its history, and the change guard decides, before anything is written, whether a change may go.

```php
use Antevemus\ASpecification\Engine\DocumentRequirementChangeCandidate;
use Antevemus\ASpecification\Engine\DocumentRequirementDrift;
use Antevemus\ASpecification\Engine\DocumentRequirementRevision;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementChangeRefusedException;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementDriftException;
use Antevemus\ASpecification\Engine\RuleChangeKind;
use Antevemus\ASpecification\Spec;
use InvalidArgumentException;

try {
    $editor->updateRequirement($rg, ['requirement_mode' => 'any'], 'RG becomes an alternative');
} catch (InvalidArgumentException $e) {
    $r1 = $e->getMessage(); // Document requirement "RG" of group "rent_docs": a requirement_mode other than all needs an alternative_set_code, ...
}

$adopted = $editor->adopt(null, 'The matrix before the audited path');
$r2 = array_map(static fn(DocumentRequirementRevision $baseline): string => $baseline->entityKey . '@' . $baseline->version, $adopted);
// ['["rent_docs","CNH","identity"]@1', '["rent_docs","CPF","identity"]@1']: rent_docs and RG had their baselines

$pdo->exec("UPDATE document_requirement SET sort_order = 9 WHERE document_type_code = 'CPF'"); // an UPDATE by hand
$r3 = array_map(static fn(DocumentRequirementDrift $drift): string => $drift->entityKey . ':' . $drift->kind->value, $editor->findDrift());
// ['["rent_docs","CPF","identity"]:modified']
try {
    $editor->setRequirementActive(new DocumentRequirementKey('rent_docs', 'CPF', 'identity'), false, 'CPF no longer accepted');
} catch (DocumentRequirementDriftException $e) {
    $r4 = $e->getDrift()->kind; // RuleDriftKind::Modified: the row is not the photo of its version
}

$guarded = $editor->withChangeGuard(
    Spec::specify(DocumentRequirementChangeCandidate::class)->must(
        static fn(DocumentRequirementChangeCandidate $change): bool => $change->kind !== RuleChangeKind::Activate || $change->actor === 'compliance',
        'COMPLIANCE_ONLY',
        'Only the compliance team switches a part of the matrix back on'
    )
);
try {
    $guarded->setGroupActive('rent_docs', true, 'Review finished', actor: 'bia');
} catch (DocumentRequirementChangeRefusedException $e) {
    $r5 = $e->getResult()->getCodes(); // ['COMPLIANCE_ONLY']: nothing was written
}
$r6 = $guarded->setGroupActive('rent_docs', true, 'Review finished', actor: 'compliance')->version; // 3
```

- **The four kinds** of drift are those of the rules (`RuleDriftKind`): `no_history`, `version_ahead` (the version was raised outside the editor), `modified` (the row is not the photo of its version: an `UPDATE` by hand that kept or lowered the version) and `deleted` (the history has the row, the table does not). For a requirement, a change of the scope or the scenario of its group by hand is a change of its photo too: the group and its requirements show as modified. A requirement deleted and loaded again by script with the same key and the same columns is the same requirement: no drift.
- **A modified row is not changed** (`DocumentRequirementDriftException`): writing on top of it would hide the change made by hand. Raise its version by hand (`UPDATE document_requirement SET version = version + 1 WHERE ...`): the change becomes a version of its own, whose baseline the next change (or `adopt()`) records. A script that changes the matrix and raises the version in the same statement needs no repair.
- **The change guard.** `withChangeGuard($specification)` returns a copy whose changes are evaluated over a `DocumentRequirementChangeCandidate` (the entity, the kind, the key, the row before and after, the versions, the changed columns, the actor, the origin and the reason; `afterDefinition()` gives the requirement after the change). Not satisfied, or not evaluable, the change is refused (`DocumentRequirementChangeRefusedException`, with the result of the guard) and nothing is written, baseline included.
- **Cache.** `PdoCatalogVersion::forRuleCatalog()` counts the rows of the three tables, so a change of a column of the matrix does not change it. Give a `CachedRuleCatalog` the history of the matrix in its version: `new PdoCatalogVersion($pdo, ['business_rule' => null, 'document_requirement_group' => null, 'document_requirement' => null, 'document_requirement_change' => 'change_id'])` (with `'business_rule_change' => 'change_id'` too when the rules are written by `RuleCatalogEditor`): every change through the editor appends to it, so the cache sees it at once. See [Caching](../caching/index.md).
- **What stays with the application**: creating and deleting rows of the matrix (by its migrations, then `adopt()`), a trigger that forbids writing the tables outside the editor (not portable), and the alert when `findDrift()` finds something. The description of the document matrix and of the engine is in [Dynamic rules](dynamic-rules.md).
