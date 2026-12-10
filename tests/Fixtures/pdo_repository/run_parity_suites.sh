#!/usr/bin/env bash
# shellcheck disable=SC2016 # the single-quoted arguments are PHP code, expanded by PHP, not by the shell
# Forward 037, D8 item 3 (2.1.0): the memory × SQL parity suites of run_portability.sh, against databases
# that are already up. The CI job "SQL parity" (.github/workflows/tests.yml) runs it against its service
# containers (PostgreSQL 17, MySQL 8.4, MariaDB 11.4); run_portability.sh brings the same three up in
# disposable local containers. The suites are the same:
#
#   - Module22_PdoRepositoryTest, Module25_PdoRepositoryComplementsTest, Module26_PdoRelationshipsTest and
#     Module27_FeatureFlagsTest (forwards 028, 031, 032 and 034);
#   - Module28_AccentInsensitiveTextTest (forward 035): the accent-insensitive battery when ext-intl is
#     loaded, the refusal of TextComparison::IgnoreCaseAndAccents when it is not; the test itself creates the
#     PostgreSQL unaccent extension for the documented PostgreSqlDialect('unaccent') option (the official
#     postgres image ships it);
#   - Module29_WildcardRegexAccentInsensitiveTest (forward 039, 2.3.0): wildcard and regex ignoring accents, the
#     battery with ext-intl (PostgreSQL translates both, MySQL/MariaDB the wildcard and refuse the regex), the
#     refusal without it;
#   - Module30_FeatureFlagsIITest (forward 040, 2.3.0): the validity window and the percentage rollout of
#     PdoFeatureFlagStore, and the additive migration of a 2.1.0 table;
#   - Module31_SpecificationSerializationTest (forward 041, 2.4.0): the spec_json column of PdoRuleCatalog,
#     findRuleByCode(), a feature flag targeted by a catalog rule and the additive migration of a 2.3.0
#     table;
#   - Module36_RuleEngineCriteriaAndAsyncDataTest (forward 048, 2.5.0): findRulesByType() and RulePrecedence
#     (InMemory = PDO = brute force), the subquery battery (inSubquery()/existsIn(), TCriteria = toSql() =
#     PHP brute force, hostile literals) and, with ext-intl, the accent battery of toCriteria() with
#     withAccentFolding() (TCriteria = toSql() = memory); without the Adianti templates next to the repository
#     the TCriteria is the stub's (the real 8.1 and 8.7 run in run_portability.sh);
#   - Module40_StateMachineRealConsumerTest (2.7.0): the state machine for a real consumer: the definitions
#     over PDO (round trip, tampering, drafts, two connections publishing at once), tenants (InMemory = PDO),
#     the code projection, a database of the 2.6 DDL and its additive migration, the acceptance replay;
#   - Module45_StateMachineAdoptionTest (2.10.0): adopting the machine in a running system: startAt() with
#     tenant, the event of the step in the outbox (the opt-in column event_snapshot, a database of the 2.9 DDL
#     and its additive migration), the JSON columns refused above VARCHAR(4000) by the database and accepted
#     by the wide variants of the DDL's header, and sendMany() == send() over random sequences;
#   - Module47_AuditedRuleCatalogTest (2.13.0, forward 060): the audited writes to the rule catalog
#     (RuleCatalogEditor over PdoRuleCatalogStore): the contract battery, the baseline, the drift, the change guard,
#     the migration of a 2.12 table, the cache signal over the history, two connections changing the same rule, and
#     the random sequences of the seeds of the module with their transcript equal to the one of memory;
#   - Module48_MessagingTest (2.14.0, forward 063): the messaging hook over PDO (PdoMessageOutbox, PdoProcessedMessageStore):
#     the contract batteries of the outbox and the inbox, the relay and the consumer over them, the column map, the failures
#     without the driver message, the tampered rows, and the property sequences of the seeds of the module through a faulty
#     in-memory broker, their transcript equal to the one of memory;
#   - Module50_OutboxLockAndRetentionTest (2.16.0, forward 065): the dispatchers of the three outboxes in
#     production over PDO (PdoLeaseLock: its battery and random sequences equal to memory, two connections racing for the
#     first acquisition, inside a transaction that goes on, two PHP processes racing for the three locks; the failure mark
#     that never reopens a delivery; the retention of the three PDO outboxes and a table of the 2.15 DDL; the property
#     sequences of dispatchers interleaved, their transcript equal to the one of memory);
#   - Module51_RuleStateAndCatalogVersionTest (2.17.0, forward 066): the state of a rule over PDO
#     (findRulesByTypeWithInactive() in one query, RulePrecedence::findRuleState() against an oracle written apart, PDO =
#     memory = cached, withAsOf()) and the description of a document group after the migration 2.17.0 of the DDL;
#   - Module52_AuditedDocumentMatrixTest (2.17.0, forward 067): the audited writes to the document requirement matrix
#     (DocumentRequirementEditor over PdoDocumentRequirementStore): the contract battery, the migration of a 2.16 matrix,
#     the key held by two rows, two connections changing the same group and requirement, and the property sequences
#     interleaved with changes outside the editor, their transcript equal to the one of memory;
#   - Module53_DocumentMatrixStateTest (2.18.0, forward 068): the state of the document requirement matrix over PDO
#     (findDocumentMatrixState() in one query, against an oracle written apart, PDO = memory = cached, `rules` equal to
#     findDocumentRules(), a group without requirements, a key held by two rows, a scope of another case);
#   - Module54_RateLimitingTest (2.19.0, forward 069): the counters of the rate limits over PDO (PdoRateLimitStore: the store
#     battery, the random sequences of the store and of the verifier with their transcript equal to the one of memory, the
#     value of a partition absent from the table, the column map, a missing table without the driver message, two
#     connections racing for the first insertion of a counter, inside a transaction that goes on) and the concurrency proof:
#     six PHP processes calling tryIncrement() on one counter never count more than the limit, and the read-then-write
#     negative control fails the same proof;
#   - Module55_AuditedEntityTest (2.20.0, forward 070): the change records of an #[Audited] entity over PDO (insert,
#     update with the changed columns only, soft and hard removal, revival, updateWhere(), removeAll*() compiled and in
#     memory, insertAll() and the cascade one record per row, PdoAuditTrail rolled back with the write);
#   - DateSqlParityTest and the soundness bench (AlgebraSoundnessTest, AlgebraSoundnessCasesTest), forward
#     037 D2/D5.
#
# Every ASPEC_PDO_{PGSQL,MYSQL,MARIADB}_{DSN,USER,PASSWORD} variable must be set: without them the suites
# warn and skip the database, which would turn this run green without testing anything, so a missing DSN
# is refused here.
#
#   ASPEC_PDO_PGSQL_DSN=... ASPEC_PDO_MYSQL_DSN=... ASPEC_PDO_MARIADB_DSN=... (and _USER/_PASSWORD) \
#       bash tests/Fixtures/pdo_repository/run_parity_suites.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
PHP=(env XDEBUG_MODE=off php -d xdebug.mode=off -d memory_limit=512M)

for family in PGSQL MYSQL MARIADB; do
    for suffix in DSN USER PASSWORD; do
        name="ASPEC_PDO_${family}_${suffix}"
        if [ -z "${!name+set}" ]; then
            echo "run_parity_suites.sh: ${name} is not set" >&2
            exit 2
        fi
    done
done

wait_for() {
    local family="$1"
    for _ in $(seq 1 120); do
        if "${PHP[@]}" -r '
            $u = strtoupper($argv[1]);
            try { $p = new PDO(getenv("ASPEC_PDO_{$u}_DSN"), getenv("ASPEC_PDO_{$u}_USER"), getenv("ASPEC_PDO_{$u}_PASSWORD"), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); $p->query("SELECT 1"); exit(0); }
            catch (Throwable $e) { exit(1); }' "$family" 2>/dev/null; then
            return 0
        fi
        sleep 1
    done
    echo "timeout waiting for ${family}" >&2
    return 1
}

wait_for pgsql
wait_for mysql
wait_for mariadb

cd "$ROOT"
"${PHP[@]}" -r '
require "tests/bootstrap.php";
foreach (glob("tests/Unit/*.php") as $f) { require_once $f; }
foreach (["Module22_PdoRepositoryTest", "Module25_PdoRepositoryComplementsTest", "Module26_PdoRelationshipsTest", "Module27_FeatureFlagsTest", "Module28_AccentInsensitiveTextTest", "Module29_WildcardRegexAccentInsensitiveTest", "Module30_FeatureFlagsIITest", "Module31_SpecificationSerializationTest", "Module36_RuleEngineCriteriaAndAsyncDataTest", "Module40_StateMachineRealConsumerTest", "Module45_StateMachineAdoptionTest", "Module47_AuditedRuleCatalogTest", "Module48_MessagingTest", "Module50_OutboxLockAndRetentionTest", "Module51_RuleStateAndCatalogVersionTest", "Module52_AuditedDocumentMatrixTest", "Module53_DocumentMatrixStateTest", "Module54_RateLimitingTest", "Module55_AuditedEntityTest"] as $suite) {
    $class = "Antevemus\\ASpecification\\Tests\\Unit\\" . $suite;
    $t = new $class();
    $t->run();
    echo $suite, " (PHP ", PHP_VERSION, extension_loaded("intl") ? ", intl " . INTL_ICU_VERSION : ", without intl", ") OK ", $t->getAssertionCount(), " assertions\n";
}
'

"${PHP[@]}" vendor/bin/phpunit --no-coverage --do-not-cache-result \
    tests/PhpUnit/DateSqlParityTest.php tests/PhpUnit/AlgebraSoundnessTest.php tests/PhpUnit/AlgebraSoundnessCasesTest.php
