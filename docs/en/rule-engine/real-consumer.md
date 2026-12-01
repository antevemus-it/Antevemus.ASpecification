# A Rule Engine for a Real Consumer: Lookup-Only Types, the Most Specific Rule and Target Labels

### 22. A Rule Engine for a Real Consumer: Lookup-Only Types, the Most Specific Rule and Target Labels (Module 36)

Since v2.5.0 the rule engine covers three things a consumer of the catalog wrote by hand (forward 048, measured at the real consumer). **Lookup-only rule types**: a catalog mixes rules that validate with rows that only hold a value the application reads (a notice window, a payment day, a switch); `registerLookupOnly()` declares those types in code, the engine skips their rules instead of failing the whole scope with `MissingRuleHandlerException`, and `getSkippedRules()` lists them. **The most specific rule of a type**: `RulePrecedence` picks, among the active rules of a type, the one of the requested scenario over the scope-global one, then a plan restriction over a product restriction over none, then the higher priority, then the smaller `code`; `findRulesByType()` reads every scenario of a type in one query. **A human label for the target**: `labelled()` reports every failure against a text built for the user, without a subclass.

```php
use Antevemus\ASpecification\Engine\DynamicSpecificationEngine;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\Engine\RulePrecedence;
use Antevemus\ASpecification\Engine\RuleSpecificationRegistry;
use Antevemus\ASpecification\Spec;

$catalog = new InMemoryRuleCatalog([
    new RuleDefinition(code: 'max_claims', name: 'Ongoing claims', ruleType: 'claim_max', intValue: 2, violationMessage: 'Too many ongoing claims.', scope: 'claim'),
    // Values the application reads: they validate nothing
    new RuleDefinition(code: 'notice_days', name: 'Notice window', ruleType: 'claim_notice', intValue: 30, scope: 'claim'),
    new RuleDefinition(code: 'notice_days_vacant', name: 'Notice window, vacant', ruleType: 'claim_notice', intValue: 45, scope: 'claim', scenario: 'vacant'),
]);
$facts = ['ongoing' => 3];

$registry = (new RuleSpecificationRegistry())
    ->registerClosure('claim_max', fn(RuleDefinition $rule) => Spec::property('ongoing', Spec::lessThanOrEqualTo($rule->getIntValue()))
        ->withCode($rule->getCode())
        ->because($rule->getViolationMessage())
        ->labelled("Ongoing claims: {$facts['ongoing']} (maximum {$rule->getIntValue()})"))
    ->registerLookupOnly('claim_notice');                       // without it: MissingRuleHandlerException

$engine = new DynamicSpecificationEngine($catalog, $registry);
$verdict = $engine->validate($facts, 'claim');
$failure = $verdict->getBlockingFailures()[0];
$failure->property;                                             // 'Ongoing claims: 3 (maximum 2)'
$failure->metadata['property_path'];                            // 'ongoing'
$engine->getSkippedRules()[0]->getCode();                       // 'notice_days'

// The most specific rule of a type: the scenario's, else the scope-global one
RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'vacant')->getIntValue();     // 45
RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'occupied')->getIntValue();   // 30
$byScenario = RulePrecedence::byScenario($catalog->findRulesByType('claim', 'claim_notice'), 'claim_notice');
array_map(fn(RuleDefinition $rule): int => $rule->getIntValue(), $byScenario);           // ['vacant' => 45]: one read
```

- **Lookup-only types** (`ILookupOnlyRuleTypes`, implemented by `RuleSpecificationRegistry`). The declaration lives in code, never in the catalog: a column "this type validates nothing" would let whoever edits a row switch a validation off. A type nobody declared and nobody handles is still a `MissingRuleHandlerException` (a mistyped `rule_type`, or the forgotten handler of a blocking rule, never becomes an approval). A type cannot be lookup only and handled at once: a closure for a lookup-only type, or the reverse, is refused when it is registered (`RuleEngineException`), and a class handler whose `supports()` accepts a lookup-only type is an "ambiguous rule type" when a rule of it is compiled. A rule of a lookup-only type that carries a `spec_json` (example 21) is a validation: the document wins over the type. `getSkippedRules()` is filled by every compilation, whatever the catalog validation mode, in catalog order.
- **Precedence** (`RulePrecedence`, static and pure). `mostSpecific($rules, $type, $scenario)` over rules already read; `findRule($catalog, $scope, $type, $scenario, $filters)` reads them in one query from a catalog implementing `IRuleTypeCatalog` (`InMemoryRuleCatalog`, `PdoRuleCatalog`), or through `findRules()` filtered by type for any other catalog (the same answer, more rows read); `byScenario()` gives the most specific rule of each scenario (scope-global rules left out) and `scenariosOf()` the scenarios, in byte order. The tie on `code` (the primary key) makes the answer independent of the order in which rules were added or read: before, the in-memory catalog broke ties by insertion and the PDO one by `code`. `findRulesByType($scope, $type, $filters)` applies the same scope, product, plan and validity filters as `findRules()`, without the scenario, ordered by priority then `code`. `IRuleCatalog` gains no method, and `findRules()` keeps its order (the order of the failures in a verdict).
- **Labels** (`LabelledSpecification`; `$spec->labelled($label)` or `Spec::labelled($label, $spec)`). Each failure of the result, rule failure or evaluation error, gets `property` = the label and `metadata['label']`; the technical property moves to `metadata['property_path']`. The answer, `isError` and the exception never change, and the label is never SQL: `toSql()`, `toCriteria()`, the ALinq compiler and the algebra see the labelled specification. Nested labels: the innermost wins (`allOf($a->labelled('A'), $b->labelled('B'))->labelled('Group')` reports A and B, and Group only names failures that had no label). `because()`/`withCode()` on the label replace message and code of each rule failure, never of an evaluation error. `simplify()` keeps the node, the codec writes it as `{"t": "labelled", "label": "...", "s": {...}}` (a document that 2.4.0 does not read), and a bound rule reported once (no failure with a code) lists two or more distinct labels in `metadata['labels']`.

### 22.4. The State of a Rule and the Label of a Document Group (Module 51)

Since v2.17.0 the catalog answers two more questions a consumer answered by hand (forward 066, measured at the real consumer). **Is the rule on, off, or missing?** `findRule()` reads active rules only, so a rule switched off and a rule that does not exist were the same `null`, and an application that treats them differently (switched off is a choice of whoever configures the catalog and turns the check off; missing, or active only out of its validity window, is a configuration gap that stops the operation) read the table itself and redid the filters of scope, scenario, product and plan. `RulePrecedence::findRuleState()` answers a `RuleState`: `kind` (`RuleStateKind::Active`, `Inactive` or `Missing`), `rule` (exactly the rule `findRule()` answers for the same arguments) and `inactive` (when no rule applies, the rules switched off that would apply, in the order of the precedence; empty when the state is Active). **The label of a pending document**: the description of a document requirement group, read with the requirements.

```php
use Antevemus\ASpecification\Engine\PdoRuleCatalog;
use Antevemus\ASpecification\Engine\RulePrecedence;

// $pdo: the tables of resources/sql/rule_catalog.ansi.sql, with the optional migration 2.17.0 of its header
$pdo->exec("INSERT INTO business_rule (code, name, rule_type, int_value, scope, product_code, plan_code, valid_from, valid_until, active) VALUES
    ('notice', 'Notice window', 'claim_notice', 30, 'claim', NULL, NULL, NULL, NULL, 'Y'),
    ('notice_gold', 'Notice window, gold plan', 'claim_notice', 60, 'claim', 'RENT', 'GOLD', NULL, NULL, 'N'),
    ('income_check', 'Income check', 'income_ratio', 30, 'claim', NULL, NULL, NULL, NULL, 'N'),
    ('max_rent', 'Maximum rent', 'max_rent', 9000, 'claim', NULL, NULL, '2025-01-01', '2025-12-31', 'Y')");
$pdo->exec("INSERT INTO document_requirement_group (id, code, scope, description) VALUES (1, 'income', 'claim', 'Proof of income of the tenant')");
$pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code) VALUES (1, 1, 'payslip')");

$catalog = new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17);
$gold = ['product_code' => 'RENT', 'plan_code' => 'GOLD', 'reference_date' => '2026-12-01'];

$notice = RulePrecedence::findRuleState($catalog, 'claim', 'claim_notice', null, $gold);
$notice->kind;                                          // RuleStateKind::Active: the generic rule, as findRule() answers
$notice->rule->getIntValue();                           // 30: notice_gold, switched off, does not cancel it
$notice->inactive;                                      // []: looked for only when no rule applies (one read here)
RulePrecedence::restrictionOf($notice->rule);           // RuleRestriction::None

$income = RulePrecedence::findRuleState($catalog, 'claim', 'income_ratio', null, $gold);
$income->kind;                                          // RuleStateKind::Inactive: the check is off
$income->inactive[0]->getCode();                        // 'income_check'
RulePrecedence::findRuleState($catalog, 'claim', 'max_rent', null, $gold)->kind;       // RuleStateKind::Missing: active, out of its window
RulePrecedence::findRuleState($catalog, 'claim', 'max_term', null, $gold)->kind;       // RuleStateKind::Missing: no rule at all

$catalog->findDocumentRules('claim')[0]->getGroupDescription();                        // 'Proof of income of the tenant'
```

- **The decision** (`findRuleState($catalog, $scope, $type, $scenario, $filters)`). Active when `findRule()` with the same arguments answers a rule, and `rule` is that rule, so the two never disagree. Otherwise Missing when an active candidate exists out of its validity window (a gap, not a choice); otherwise Inactive when a candidate is switched off; otherwise Missing. A candidate is a rule of the type of the scope (or global), of the requested scenario or of none, whose product and plan restrictions the filters meet; a rule switched off counts only within its own validity window (out of it there is no configuration). **A specific rule switched off does not cancel a generic one that is on**: the state is Active with the generic rule, as `findRule()` answers. When a rule applies (the common case) the catalog is read once, by `findRule()`, and `inactive` is empty; only when none applies is the read below made, and `inactive` filled.
- **The capability** (`IRuleStateCatalog`, a separate interface that extends `IRuleTypeCatalog`; `IRuleCatalog` and `IRuleTypeCatalog` gain no method). `findRulesByTypeWithInactive($scope, $type, $filters)` returns the rules of a type, active and switched off, with the scope, product and plan narrowing of `findRulesByType()`; the validity window (`reference_date` and `PdoRuleCatalog::withAsOf()`) narrows the rules switched off only, so that an active rule out of its window can be told from no rule. `InMemoryRuleCatalog` and `PdoRuleCatalog` implement it (one query: the predicates of `findRulesByType()` without `active = 'Y'`, the window of `withAsOf()` for the inactive rows only), and `CachedRuleCatalog::decorate()` keeps it (example 23.2). `findRuleState()` over a catalog without it throws a `LogicException` naming the capability: it never answers Missing without a way to know.
- **The level of a rule** (`RulePrecedence::restrictionOf($rule)`): `RuleRestriction::Plan`, `Product` or `None`, the reading the precedence makes (a plan restriction over a product restriction over none), for a report that shows at which level a rule stands. The order of the precedence does not change.
- **The label of a document group** (`IDescribedDocumentRuleDefinition::getGroupDescription()`, a separate interface that extends `IDocumentRuleDefinition`, implemented by `DocumentRuleDefinition`). `PdoRuleCatalog` reads the `description` column of `document_requirement_group` when told so (`columns: PdoRuleCatalog::COLUMNS_SINCE_2_17`, or `['group_description' => '<real column>']`); without the mapping the SQL of `findDocumentRules()` is the one of 2.16.0 and the description is `null`. The column comes from the optional migration 2.17.0 of the header of the reference DDL: `ALTER TABLE document_requirement_group ADD COLUMN description VARCHAR(255);`.
