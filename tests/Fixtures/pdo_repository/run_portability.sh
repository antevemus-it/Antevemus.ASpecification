#!/usr/bin/env bash
# Forward 028, RN-03, forward 031, RN-04 and forward 032, D5: runs Module22_PdoRepositoryTest,
# Module25_PdoRepositoryComplementsTest and Module26_PdoRelationshipsTest against real PostgreSQL 17
# and MySQL 8.4 in disposable containers (Module 26 also opens an unbuffered MySQL connection); Module 22
# also runs its text-operator parity on MariaDB 11.4 (1.14.0), which shares the MySQL dialect.
# Forward 034, RN-02 (2.1.0): Module27_FeatureFlagsTest runs its PdoFeatureFlagStore contract battery
# on the three of them (PostgreSQL 17, MySQL 8.4 and MariaDB 11.4).
# Forward 037, D2/D5 (2.1.0): DateSqlParityTest on the three of them, and the soundness bench with ext-intl.
# Forward 039, RN-02 (2.3.0): Module29_WildcardRegexAccentInsensitiveTest, wildcard and regex ignoring accents,
# next to Module 28 (host PHP without intl: the refusal; intl containers: the battery on the three databases).
# Forward 040, RN-04 (2.3.0): Module30_FeatureFlagsIITest, the validity window and the percentage rollout of
# PdoFeatureFlagStore (and the additive migration of a 2.1.0 table) on the three of them.
# Forward 041 (2.4.0): Module31_SpecificationSerializationTest, the spec_json column of PdoRuleCatalog,
# findRuleByCode(), a feature flag targeted by a catalog rule and the additive migration of a 2.3.0 table,
# on the three of them; and the codec tests (SpecificationCodecTest) with ext-intl in the PHP containers.
# Forward 048 (2.5.0): Module36_RuleEngineCriteriaAndAsyncDataTest, findRulesByType()/RulePrecedence (InMemory =
# PDO = brute force) and the subquery battery on the host (no intl), and again in the PHP containers with
# ext-intl, where the accent battery of toCriteria() with withAccentFolding() runs too; the TCriteria is dumped
# by the REAL Adianti 8.1.0 and 8.7.0 of ../Antevemus.AdiantiTemplates (mounted read-only) and executed on the
# three databases.
# 2.7.0: Module40_StateMachineRealConsumerTest, the state machine for a real consumer (legacy state codes, the
# versioned definitions with drafts over PDO, two connections publishing at once, tenants InMemory = PDO, a
# database of the 2.6 DDL and its additive migration, the acceptance replay) on the three of them.
# 2.10.0: Module45_StateMachineAdoptionTest, adopting the machine in a running system (startAt() with tenant, the
# event of the step in the outbox through the opt-in column, the 2.9 DDL and its additive migration, the wide JSON
# columns of the DDL's header, sendMany() == send() over random sequences) on the three of them.
# 2.13.0 (forward 060): Module47_AuditedRuleCatalogTest, the audited writes to the rule catalog (RuleCatalogEditor
# over PdoRuleCatalogStore: the contract battery, the baseline, the drift, the change guard, the migration of a 2.12
# table, the cache signal over the history, two connections changing the same rule, and the random sequences of the
# seeds of the module with their transcript equal to the one of memory) on the three of them.
# 2.14.0 (forward 063): Module48_MessagingTest, the messaging hook (PdoMessageOutbox and PdoProcessedMessageStore: the
# contract batteries of the outbox and the inbox, the relay and the consumer over them, the column map, the failures without
# the driver message, the tampered rows, and the property sequences of the seeds of the module through a faulty in-memory
# broker with their transcript equal to the one of memory) on the three of them.
# 2.16.0 (forward 065): Module50_OutboxLockAndRetentionTest, the dispatchers of the three outboxes in production
# (PdoLeaseLock: its battery, its random sequences equal to memory, two connections racing for the first acquisition, inside
# a transaction that goes on, and two PHP processes racing for the three locks; the failure mark that never reopens a
# delivery; the retention of the three PDO outboxes, its sequences equal to memory and a table of the 2.15 DDL; the property
# sequences of two and three dispatchers interleaved, their transcript equal to the one of memory) on the three of them.
# 2.17.0 (forward 066): Module51_RuleStateAndCatalogVersionTest, the state of a rule (findRulesByTypeWithInactive() in one
# query, RulePrecedence::findRuleState() against an oracle written apart, PDO = memory = cached, withAsOf()), the
# description of a document group (the migration 2.17.0 of the header of the DDL) on the three of them.
# 2.17.0 (forward 067): Module52_AuditedDocumentMatrixTest, the audited writes to the document requirement matrix
# (DocumentRequirementEditor over PdoDocumentRequirementStore: the contract battery, the migration of a 2.16 matrix, the
# key held by two rows, two connections changing the same group and requirement, and the property sequences interleaved
# with changes outside the editor, their transcript equal to the one of memory) on the three of them.
# 2.18.0 (forward 068): Module53_DocumentMatrixStateTest, the state of the document requirement matrix
# (findDocumentMatrixState() in one query against an oracle written apart, PDO = memory = cached, `rules` equal to
# findDocumentRules(), a group without requirements, a key held by two rows, a scope of another case, where MySQL and
# MariaDB compare without case) on the three of them.
# 2.19.0 (forward 069): Module54_RateLimitingTest, the counters of the rate limits (PdoRateLimitStore: the store battery, the
# random sequences of the store and of the verifier equal to memory, the value of a partition absent from the table, the
# column map, two connections racing for the first insertion of a counter, inside a transaction that goes on) and the
# concurrency proof (six PHP processes on one counter never pass the limit; the read-then-write control fails it) on the
# three of them.
# 2.20.0 (forward 070): Module55_AuditedEntityTest, the change records of an #[Audited] entity (every write path, one
# record per row, the trail rolled back with the write) on the three of them.
# 2.8.0: Module43_DistributedCacheTest over a real Redis 7.4 (disposable container) through the development PSR-16
# client of the suite (tests/Support/RedisCache.php, RESP over TCP; nothing enters require): two servers sharing
# one cache with real TTLs, and a second PHP process reading the catalog entries and routing clusters this one wrote.
# Ports are bound to 127.0.0.1 on random free ports; all
# containers are removed on exit, also on failure or interruption. No other database or host is touched.
#
#   bash tests/Fixtures/pdo_repository/run_portability.sh
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
TAG="aspec028-$$-${RANDOM}"
PG="${TAG}-pg"
MY="${TAG}-my"
MA="${TAG}-ma"
RD="${TAG}-redis"
PHP=(env XDEBUG_MODE=off php -d xdebug.mode=off)

cleanup() {
    docker rm -f "$PG" "$MY" "$MA" "$RD" >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

free_port() {
    "${PHP[@]}" -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);'
}

PG_PORT="$(free_port)"
MY_PORT="$(free_port)"
MA_PORT="$(free_port)"

docker run -d --rm --name "$PG" -e POSTGRES_PASSWORD=aspec -e POSTGRES_DB=aspec \
    -p "127.0.0.1:${PG_PORT}:5432" postgres:17 >/dev/null
docker run -d --rm --name "$MY" -e MYSQL_ROOT_PASSWORD=aspec -e MYSQL_DATABASE=aspec \
    -p "127.0.0.1:${MY_PORT}:3306" mysql:8.4 >/dev/null
docker run -d --rm --name "$MA" -e MARIADB_ROOT_PASSWORD=aspec -e MARIADB_DATABASE=aspec \
    -p "127.0.0.1:${MA_PORT}:3306" mariadb:11.4 >/dev/null

export ASPEC_PDO_PGSQL_DSN="pgsql:host=127.0.0.1;port=${PG_PORT};dbname=aspec"
export ASPEC_PDO_PGSQL_USER=postgres
export ASPEC_PDO_PGSQL_PASSWORD=aspec
export ASPEC_PDO_MYSQL_DSN="mysql:host=127.0.0.1;port=${MY_PORT};dbname=aspec;charset=utf8mb4"
export ASPEC_PDO_MYSQL_USER=root
export ASPEC_PDO_MYSQL_PASSWORD=aspec
export ASPEC_PDO_MARIADB_DSN="mysql:host=127.0.0.1;port=${MA_PORT};dbname=aspec;charset=utf8mb4"
export ASPEC_PDO_MARIADB_USER=root
export ASPEC_PDO_MARIADB_PASSWORD=aspec

wait_for() {
    local family="$1"
    for _ in $(seq 1 120); do
        if "${PHP[@]}" -r '
            $f = $argv[1]; $u = strtoupper($f);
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
foreach (["Module22_PdoRepositoryTest", "Module25_PdoRepositoryComplementsTest", "Module26_PdoRelationshipsTest", "Module27_FeatureFlagsTest", "Module30_FeatureFlagsIITest", "Module31_SpecificationSerializationTest", "Module36_RuleEngineCriteriaAndAsyncDataTest", "Module40_StateMachineRealConsumerTest", "Module45_StateMachineAdoptionTest", "Module47_AuditedRuleCatalogTest", "Module48_MessagingTest", "Module50_OutboxLockAndRetentionTest", "Module51_RuleStateAndCatalogVersionTest", "Module52_AuditedDocumentMatrixTest", "Module53_DocumentMatrixStateTest", "Module54_RateLimitingTest", "Module55_AuditedEntityTest"] as $suite) {
    $class = "Antevemus\\ASpecification\\Tests\\Unit\\" . $suite;
    $t = new $class();
    $t->run();
    echo $suite, " OK ", $t->getAssertionCount(), " assertions\n";
}
'

# Forward 037, D5 (2.1.0): memory × SQL parity of the date-time comparison leaves (equalTo/notEqual/in by
# instant) on the three databases, through PHPUnit (the test reads the same ASPEC_PDO_* variables).
"${PHP[@]}" vendor/bin/phpunit --do-not-cache-result tests/PhpUnit/DateSqlParityTest.php

# Forward 035, RN-02 and RN-03 (2.1.0): Module28_AccentInsensitiveTextTest. The host PHP runs it as it is
# (without ext-intl it checks the refusal of TextComparison::IgnoreCaseAndAccents); the accent-insensitive
# battery needs ext-intl, so it also runs in disposable php:8.2-cli and php:8.4-cli containers with intl,
# pdo_pgsql and pdo_mysql (each image built once, tagged aspec-portability-php<version>-intl), on the host
# network against the same three databases, the repository mounted read-only. The PostgreSQL database
# gets the unaccent extension, the documented option of PostgreSqlDialect.
docker exec "$PG" psql -U postgres -d aspec -qc 'CREATE EXTENSION IF NOT EXISTS unaccent' >/dev/null
MODULE28='
require "tests/bootstrap.php";
require_once "tests/Unit/Module28_AccentInsensitiveTextTest.php";
$t = new Antevemus\ASpecification\Tests\Unit\Module28_AccentInsensitiveTextTest();
$t->run();
echo "Module28_AccentInsensitiveTextTest (PHP ", PHP_VERSION, extension_loaded("intl") ? ", intl " . INTL_ICU_VERSION : ", sem intl", ") OK ", $t->getAssertionCount(), " assertions\n";
'
MODULE36='
require "tests/bootstrap.php";
foreach (glob("tests/Unit/*.php") as $f) { require_once $f; }
$t = new Antevemus\ASpecification\Tests\Unit\Module36_RuleEngineCriteriaAndAsyncDataTest();
$t->run();
echo "Module36_RuleEngineCriteriaAndAsyncDataTest (PHP ", PHP_VERSION, extension_loaded("intl") ? ", intl " . INTL_ICU_VERSION : ", sem intl", ") OK ", $t->getAssertionCount(), " assertions\n";
'
MODULE29='
require "tests/bootstrap.php";
require_once "tests/Unit/Module29_WildcardRegexAccentInsensitiveTest.php";
$t = new Antevemus\ASpecification\Tests\Unit\Module29_WildcardRegexAccentInsensitiveTest();
$t->run();
echo "Module29_WildcardRegexAccentInsensitiveTest (PHP ", PHP_VERSION, extension_loaded("intl") ? ", intl " . INTL_ICU_VERSION : ", sem intl", ") OK ", $t->getAssertionCount(), " assertions\n";
'
"${PHP[@]}" -r "$MODULE28"
"${PHP[@]}" -r "$MODULE29"
for version in 8.2 8.4; do
    image="aspec-portability-php${version}-intl"
    if ! docker image inspect "$image" >/dev/null 2>&1; then
        docker build -q -t "$image" - >/dev/null <<DOCKERFILE
FROM php:${version}-cli
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libpq-dev \
    && docker-php-ext-install intl pdo_pgsql pdo_mysql && rm -rf /var/lib/apt/lists/*
DOCKERFILE
    fi
    mounts=(-v "${ROOT}:/w/Antevemus.ASpecification:ro")
    if [ -d "${ROOT}/../Antevemus.AlinqCollection" ]; then
        mounts+=(-v "$(cd "${ROOT}/../Antevemus.AlinqCollection" && pwd):/w/Antevemus.AlinqCollection:ro")
    fi
    if [ -d "${ROOT}/../Antevemus.AdiantiTemplates" ]; then
        mounts+=(-v "$(cd "${ROOT}/../Antevemus.AdiantiTemplates" && pwd):/w/Antevemus.AdiantiTemplates:ro")
    fi
    docker run --rm --network host "${mounts[@]}" -w /w/Antevemus.ASpecification \
        -e ASPEC_PDO_PGSQL_DSN -e ASPEC_PDO_PGSQL_USER -e ASPEC_PDO_PGSQL_PASSWORD \
        -e ASPEC_PDO_MYSQL_DSN -e ASPEC_PDO_MYSQL_USER -e ASPEC_PDO_MYSQL_PASSWORD \
        -e ASPEC_PDO_MARIADB_DSN -e ASPEC_PDO_MARIADB_USER -e ASPEC_PDO_MARIADB_PASSWORD \
        "$image" php -d memory_limit=512M -r "$MODULE28"
    docker run --rm --network host "${mounts[@]}" -w /w/Antevemus.ASpecification \
        -e ASPEC_PDO_PGSQL_DSN -e ASPEC_PDO_PGSQL_USER -e ASPEC_PDO_PGSQL_PASSWORD \
        -e ASPEC_PDO_MYSQL_DSN -e ASPEC_PDO_MYSQL_USER -e ASPEC_PDO_MYSQL_PASSWORD \
        -e ASPEC_PDO_MARIADB_DSN -e ASPEC_PDO_MARIADB_USER -e ASPEC_PDO_MARIADB_PASSWORD \
        "$image" php -d memory_limit=512M -r "$MODULE29"
    docker run --rm --network host "${mounts[@]}" -w /w/Antevemus.ASpecification \
        -e ASPEC_PDO_PGSQL_DSN -e ASPEC_PDO_PGSQL_USER -e ASPEC_PDO_PGSQL_PASSWORD \
        -e ASPEC_PDO_MYSQL_DSN -e ASPEC_PDO_MYSQL_USER -e ASPEC_PDO_MYSQL_PASSWORD \
        -e ASPEC_PDO_MARIADB_DSN -e ASPEC_PDO_MARIADB_USER -e ASPEC_PDO_MARIADB_PASSWORD \
        "$image" php -d memory_limit=512M -r "$MODULE36"
    # Forward 037, D2 and D5 (2.1.0): the soundness bench with ext-intl (the accent-insensitive leaves join
    # the pool) and the date parity, on PHP 8.2 and 8.4.
    docker run --rm --network host "${mounts[@]}" -w /w/Antevemus.ASpecification \
        -e ASPEC_PDO_PGSQL_DSN -e ASPEC_PDO_PGSQL_USER -e ASPEC_PDO_PGSQL_PASSWORD \
        -e ASPEC_PDO_MYSQL_DSN -e ASPEC_PDO_MYSQL_USER -e ASPEC_PDO_MYSQL_PASSWORD \
        -e ASPEC_PDO_MARIADB_DSN -e ASPEC_PDO_MARIADB_USER -e ASPEC_PDO_MARIADB_PASSWORD \
        "$image" php -d memory_limit=512M vendor/bin/phpunit --do-not-cache-result \
        tests/PhpUnit/AlgebraSoundnessTest.php tests/PhpUnit/AlgebraSoundnessCasesTest.php tests/PhpUnit/DateSqlParityTest.php \
        tests/PhpUnit/SpecificationCodecTest.php
done

# 2.8.0: the shared-cache scenarios of Module 43 over a real Redis (see the header).
RD_PORT="$(free_port)"
docker run -d --rm --name "$RD" -p "127.0.0.1:${RD_PORT}:6379" redis:7.4-alpine >/dev/null
export ASPEC_REDIS_DSN="tcp://127.0.0.1:${RD_PORT}"
for _ in $(seq 1 60); do
    if docker exec "$RD" redis-cli ping 2>/dev/null | grep -q PONG; then
        break
    fi
    sleep 1
done
"${PHP[@]}" -r '
require "tests/bootstrap.php";
require_once "tests/Unit/Module43_DistributedCacheTest.php";
$t = new Antevemus\ASpecification\Tests\Unit\Module43_DistributedCacheTest();
$t->run();
echo "Module43_DistributedCacheTest (Redis ", getenv("ASPEC_REDIS_DSN"), ") OK ", $t->getAssertionCount(), " assertions\n";
'
