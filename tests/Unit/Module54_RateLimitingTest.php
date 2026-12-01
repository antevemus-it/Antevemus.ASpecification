<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Unit;

use Antevemus\ASpecification\Cache\CachedRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\RateLimiting\CatalogRateLimitPolicyProvider;
use Antevemus\ASpecification\RateLimiting\CatalogRateLimitRule;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitConfigurationException;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitExceededException;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitPolicyMissingException;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitStoreException;
use Antevemus\ASpecification\RateLimiting\HmacRateLimitKeyHasher;
use Antevemus\ASpecification\RateLimiting\InMemoryRateLimitErrorReporter;
use Antevemus\ASpecification\RateLimiting\InMemoryRateLimitStore;
use Antevemus\ASpecification\RateLimiting\IRateLimitErrorReporter;
use Antevemus\ASpecification\RateLimiting\IRateLimitKeyHasher;
use Antevemus\ASpecification\RateLimiting\IRateLimitStore;
use Antevemus\ASpecification\RateLimiting\IRateLimitStoreRetention;
use Antevemus\ASpecification\RateLimiting\PdoRateLimitStore;
use Antevemus\ASpecification\RateLimiting\RateLimitContext;
use Antevemus\ASpecification\RateLimiting\RateLimitDecision;
use Antevemus\ASpecification\RateLimiting\RateLimiter;
use Antevemus\ASpecification\RateLimiting\RateLimitPolicy;
use Antevemus\ASpecification\RateLimiting\RateLimitRule;
use Antevemus\ASpecification\RateLimiting\RateLimitStoreFailure;
use Antevemus\ASpecification\RateLimiting\RateLimitStoreSupport;
use Antevemus\ASpecification\Tests\Support\ArrayCache;
use Antevemus\ASpecification\Tests\Support\Module50HookPdo;
use Antevemus\ASpecification\Tests\Support\ReadmeBlocks;
use Antevemus\ASpecification\Tests\TestCase;
use Closure;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use Psr\SimpleCache\CacheInterface;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use Throwable;

/**
 * Module54_RateLimitingTest - Forward 069 (2.19.0): rate limiting, the common base of the HTTP limit and the limit of an
 * operation (namespace RateLimiting\).
 *
 * - D1/D2: the rule (its refusals, the fixed window aligned to the clock, the ban), the policy (its refusals, the rules
 *   switched off), the context (its refusals, the values never shown), the decision (its invariants) and the exception;
 * - D3: HmacRateLimitKeyHasher: 64 hexadecimal characters, the composition derived again here (pinned), each part and
 *   the secret changing the key, no two compositions colliding, the normalizer per partition, the secret never shown;
 * - D4: the store battery (the conditional increment up to the limit, the increment without ceiling, the windows and
 *   the keys apart, the ban that writes nothing, the end of the window, reset, the retention strictly before the
 *   instant, the earliest end first, in batches, the arguments), on memory, SQLite and, with
 *   ASPEC_PDO_{PGSQL,MYSQL,MARIADB}_DSN, PostgreSQL, MySQL and MariaDB; random sequences of fixed seeds against a model
 *   written apart, their transcript equal in every store; the PDO store alone: the column map, a missing table without
 *   the driver message, the race of the first insertion between two connections (the limit holds there too), inside a
 *   transaction of the caller that goes on (the savepoint), a failing INSERT;
 * - D4/D8, the concurrency proof: N PHP processes calling tryIncrement() on ONE counter never count more than the
 *   limit, on a SQLite file in WAL and on the three servers; the negative control, a read-then-write store planted here,
 *   fails the same proof;
 * - D5: the two phases (a rule at its limit does not spend the other; both passing count both; a rule that refuses in
 *   the second phase, the rules before it counted), the rule a denial names (a ban, then the longest wait, then the
 *   first), the window (the last second and the first of the next one in different counters, the exact retry delay),
 *   status(), consume() without ceiling, reset(), the partition missing from the context (nothing read or written),
 *   the store that fails under Deny and Allow, always reported, a reporter that fails ignored; random sequences of
 *   checks, statuses, consumptions, resets and clock moves against a model written apart, equal in every store;
 * - D3/D8: the value of a partition is in no store, exception or message, and the negative control (a hasher that
 *   keeps the value) puts it there;
 * - D6: the policy from the rule catalog (Active, Inactive, Missing; the limit changed in the catalog keeps the
 *   counter; a rule without its limit or its window refused; the plan's own limit; through the cache);
 * - D7: the login that waits longer after each burst of failures, with three rules and consume() on a failure only: an
 *   attempt refused during the wait counts nothing and does not make the wait longer;
 * - D9: examples 28 to 28.4 run as written, the same code in both languages;
 * - the coverage guard: every file of src/ at `@version 2.19.0` of forward 069 is declared here, imported, loaded and in
 *   the mutation scope; the page is in both navigations.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Unit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class Module54_RateLimitingTest extends TestCase
{
    /** Files of src/ born in 2.19.0 by forward 069. */
    public const NEW_FILES = [
        'RateLimiting/CatalogRateLimitPolicyProvider',
        'RateLimiting/CatalogRateLimitRule',
        'RateLimiting/Exceptions/RateLimitConfigurationException',
        'RateLimiting/Exceptions/RateLimitExceededException',
        'RateLimiting/Exceptions/RateLimitPolicyMissingException',
        'RateLimiting/Exceptions/RateLimitStoreException',
        'RateLimiting/HmacRateLimitKeyHasher',
        'RateLimiting/IRateLimitErrorReporter',
        'RateLimiting/IRateLimitKeyHasher',
        'RateLimiting/IRateLimitStore',
        'RateLimiting/IRateLimitStoreRetention',
        'RateLimiting/InMemoryRateLimitErrorReporter',
        'RateLimiting/InMemoryRateLimitStore',
        'RateLimiting/PdoRateLimitStore',
        'RateLimiting/RateLimitContext',
        'RateLimiting/RateLimitDecision',
        'RateLimiting/RateLimitPolicy',
        'RateLimiting/RateLimitRule',
        'RateLimiting/RateLimitStoreFailure',
        'RateLimiting/RateLimitStoreSupport',
        'RateLimiting/RateLimiter',
    ];

    /** Seeds of the properties (D8): fixed. */
    private const SEEDS = [20261211, 20261212, 20261213];

    private const STEPS = 400;

    private const STEPS_SERVER = 120;

    /** The concurrency proof: processes, attempts of each one, the limit of the counter. */
    private const PROCESSES = 6;

    private const ATTEMPTS = 25;

    private const LIMIT = 60;

    private const DDL = __DIR__ . '/../../resources/sql/rate_limit.ansi.sql';

    private const PAGE = 'rate-limiting/index.md';

    private const SECRET = 'module-54-secret-of-at-least-32-bytes';

    /** The value planted in the partitions: it must never reach a store, an exception or a message. */
    private const PLANTED = 'Planted.Value-198.51.100.77@example.test';

    /** A day boundary (and so a boundary of every window of the module). */
    private const T0 = 1_799_971_200;

    private int $now = self::T0;

    /** @var array<string, array<string, int>> label => what the property reached */
    public array $totals = [];

    public function run(): void
    {
        $this->testValueObjects();
        $this->testDecisionAndException();
        $this->testHasher();
        $this->storeBattery('memória', static fn(): InMemoryRateLimitStore => new InMemoryRateLimitStore());
        $memory = new InMemoryRateLimitStore();
        $this->testDefaultBatch('memória', $memory, static function (int $count) use ($memory): void {
            for ($i = 0; $i < $count; $i++) {
                $memory->increment(sprintf('batch-%05d', $i), 0, 60 + ($i % 3));
            }
        });
        $stores = [];
        $limiters = [];
        foreach (self::SEEDS as $seed) {
            $stores[$seed] = $this->storeProperty($seed, new InMemoryRateLimitStore(), self::STEPS);
            $limiters[$seed] = $this->limiterProperty($seed, new InMemoryRateLimitStore(), self::STEPS, 'memória');
        }
        fwrite(STDOUT, '    [069] propriedade do verificador em memória (sementes ' . implode(', ', self::SEEDS) . '): ' . json_encode($this->totals['memória'], JSON_UNESCAPED_UNICODE) . "\n");
        foreach (['allowed', 'denied', 'denied by two rules', 'ban', 'reset'] as $case) {
            $this->assertTrue(($this->totals['memória'][$case] ?? 0) > 0, "D8: o gerador alcança o caso «{$case}»");
        }
        $this->testTwoPhases();
        $this->testWindows();
        $this->testStatusConsumeAndReset();
        $this->testConfiguration();
        $this->testStoreFailures();
        $this->testCatalog();
        $this->testLoginWaitsLonger();
        $this->testRawValueNeverStored('memória', new InMemoryRateLimitStore(), static fn(IRateLimitStore $s): string => json_encode($s instanceof InMemoryRateLimitStore ? $s->counters() : []));
        $this->testExamplesAreTheSameInBothLanguages();

        if (!extension_loaded('pdo_sqlite')) {
            fwrite(STDOUT, "    [AVISO] pdo_sqlite ausente; o Módulo 54 roda só a parte em memória.\n");
            $this->testCoverageGuard(false);

            return;
        }
        $this->runDatabase('SQLite', 'sqlite', static fn(): PDO => self::sqlite(), $stores, $limiters, self::STEPS, self::SEEDS);
        $this->testPdoProtocol();
        $this->testSqliteFile();
        $this->testExamples();

        foreach (['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $family => $label) {
            $pdo = self::connectFromEnvironment($family);
            if ($pdo === null) {
                fwrite(STDOUT, '    [AVISO] ASPEC_PDO_' . strtoupper($family) . "_DSN não definido; Módulo 54 em {$label} pulado.\n");
                continue;
            }
            $before = $this->getAssertionCount();
            $short = [];
            $shortLimiters = [];
            foreach ([self::SEEDS[0]] as $seed) {
                $short[$seed] = $this->storeProperty($seed, new InMemoryRateLimitStore(), self::STEPS_SERVER);
                $shortLimiters[$seed] = $this->limiterProperty($seed, new InMemoryRateLimitStore(), self::STEPS_SERVER, null);
            }
            $connect = static fn(): PDO => self::connectFromEnvironment($family) ?? throw new RuntimeException('no connection');
            $this->runDatabase($label, $family, $connect, $short, $shortLimiters, self::STEPS_SERVER, [self::SEEDS[0]]);
            $this->testRaces($label, $family, static fn(): Module50HookPdo => self::hookedFromEnvironment($family), $connect);
            $this->testConcurrency($label, self::environmentDsn($family), $connect);
            self::dropSchema($pdo);
            fwrite(STDOUT, "    [069] {$label} " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ': bateria, propriedades, corridas e concorrência OK (' . ($this->getAssertionCount() - $before) . " asserções)\n");
        }

        $this->testCoverageGuard(true);
    }

    // =====================================================================
    // D1/D2: the rule, the policy, the context
    // =====================================================================

    private function testValueObjects(): void
    {
        $rule = new RateLimitRule('per_minute', 3, 60, 'ip');
        $this->assertEquals(['per_minute', 3, 60, 'ip', false], [$rule->name, $rule->limit, $rule->windowSeconds, $rule->partition, $rule->isBan()], 'D1: a regra guarda o que recebeu');
        $this->assertTrue((new RateLimitRule('ban', 0, 60, 'ip'))->isBan(), 'D1: limite 0 é banimento');
        foreach ([[0, 0], [59, 0], [60, 60], [61, 60], [119, 60], [120, 120], [-1, -60], [-60, -60], [-61, -120]] as [$now, $start]) {
            $this->assertEquals($start, $rule->windowStart($now), "D1: janela de {$now} começa em {$start}");
            $this->assertEquals($start + 60, $rule->windowEnd($now), "D1: janela de {$now} acaba em " . ($start + 60));
        }
        $this->assertEquals(self::T0, (new RateLimitRule('d', 1, 86400, 'ip'))->windowStart(self::T0 + 86399), 'D1: janela de um dia alinhada ao relógio');
        $refused = [
            'nome vazio' => static fn() => new RateLimitRule('', 1, 60, 'ip'),
            'nome em branco' => static fn() => new RateLimitRule('  ', 1, 60, 'ip'),
            'nome longo' => static fn() => new RateLimitRule(str_repeat('n', 121), 1, 60, 'ip'),
            'partição vazia' => static fn() => new RateLimitRule('r', 1, 60, ''),
            'limite negativo' => static fn() => new RateLimitRule('r', -1, 60, 'ip'),
            'janela 0' => static fn() => new RateLimitRule('r', 1, 0, 'ip'),
            'janela negativa' => static fn() => new RateLimitRule('r', 1, -60, 'ip'),
        ];
        foreach ($refused as $case => $build) {
            $this->assertThrows(InvalidArgumentException::class, $build, "D1: a regra recusa {$case}");
        }
        $this->assertEquals(120, mb_strlen((new RateLimitRule(str_repeat('é', 120), 1, 60, 'ip'))->name), 'D1: 120 caracteres cabem');
        $this->assertEquals('The name of a rate limit rule must have 1 to 120 characters and not be blank, 121 given.', $this->messageOf(static fn() => new RateLimitRule(str_repeat('é', 121), 1, 60, 'ip')), 'D1: a mensagem conta caracteres, não bytes');
        $second = new RateLimitRule('per_second', 1, 1, 'ip');
        $this->assertEquals([1, self::T0 + 5, self::T0 + 6], [$second->windowSeconds, $second->windowStart(self::T0 + 5), $second->windowEnd(self::T0 + 5)], 'D1: a janela de 1 segundo vale (a fronteira)');

        $a = new RateLimitRule('a', 1, 60, 'ip');
        $b = new RateLimitRule('b', 2, 60, 'ip');
        $policy = new RateLimitPolicy('p', [$a, $b], RateLimitStoreFailure::Deny, ['c']);
        $this->assertEquals(['p', [$a, $b], RateLimitStoreFailure::Deny, ['c']], [$policy->name, $policy->rules, $policy->onStoreFailure, $policy->inactiveRules], 'D1: a política guarda o que recebeu');
        $this->assertTrue($policy->rule('b') === $b && $policy->rule('c') === null && $policy->rule('x') === null, 'D1: rule() acha só as que limitam');
        $this->assertTrue($policy->isInactive('c') && !$policy->isInactive('a'), 'D1: isInactive()');
        $this->assertEquals(['x'], (new RateLimitPolicy('p', [], RateLimitStoreFailure::Allow, ['x']))->inactiveRules, 'D1: uma política só de regras desligadas vale');
        $this->assertEquals(['deny', 'allow'], [RateLimitStoreFailure::Deny->value, RateLimitStoreFailure::Allow->value], 'D1: os dois casos');
        $refusedPolicies = [
            'nome vazio' => static fn() => new RateLimitPolicy('', [$a], RateLimitStoreFailure::Deny),
            'nenhuma regra' => static fn() => new RateLimitPolicy('p', [], RateLimitStoreFailure::Deny),
            'nome repetido' => static fn() => new RateLimitPolicy('p', [$a, new RateLimitRule('a', 5, 60, 'user')], RateLimitStoreFailure::Deny),
            'nome repetido entre ligada e desligada' => static fn() => new RateLimitPolicy('p', [$a], RateLimitStoreFailure::Deny, ['a']),
            'desligada repetida' => static fn() => new RateLimitPolicy('p', [$a], RateLimitStoreFailure::Deny, ['x', 'x']),
            'regra de outro tipo' => static fn() => new RateLimitPolicy('p', [$a, 'b'], RateLimitStoreFailure::Deny),
            'desligada de outro tipo' => static fn() => new RateLimitPolicy('p', [$a], RateLimitStoreFailure::Deny, [1]),
            'desligada em branco' => static fn() => new RateLimitPolicy('p', [$a], RateLimitStoreFailure::Deny, [' ']),
        ];
        foreach ($refusedPolicies as $case => $build) {
            $this->assertThrows(InvalidArgumentException::class, $build, "D1: a política recusa {$case}");
        }
        $repeated = $this->assertThrows(InvalidArgumentException::class, static fn() => new RateLimitPolicy('p', [$a, $b], RateLimitStoreFailure::Deny, ['b']));
        $this->assertTrue(str_contains($repeated->getMessage(), '"b"'), 'D1: a mensagem nomeia a regra repetida');

        $context = new RateLimitContext(['ip' => self::PLANTED, 'user' => 90287163]);   // an int no object handle of var_dump() can equal
        $this->assertEquals([true, false, self::PLANTED, '90287163', ['ip', 'user']], [$context->has('ip'), $context->has('login'), $context->value('ip'), $context->value('user'), $context->partitions()], 'D2: o contexto guarda strings e inteiros como texto');
        $with = $context->with('login', 'alice')->with('ip', '203.0.113.1');
        $this->assertEquals(['203.0.113.1', 'alice', self::PLANTED], [$with->value('ip'), $with->value('login'), $context->value('ip')], 'D2: with() é uma cópia');
        $missing = $this->assertThrows(RateLimitConfigurationException::class, static fn() => $context->value('login'), 'D2: partição ausente é erro de configuração');
        $this->assertTrue(str_contains($missing->getMessage(), '"login"') && str_contains($missing->getMessage(), 'ip, user') && !str_contains($missing->getMessage(), self::PLANTED), 'D2: a mensagem nomeia as partições, nunca o valor');
        $this->assertTrue(str_contains($this->messageOf(static fn() => (new RateLimitContext())->value('ip')), '(it carries: none)'), 'D2: contexto vazio');
        $digits = new RateLimitContext(['user' => 'u', '42' => 'x', 'ip' => 'y']);   // PHP keeps the key '42' as an int
        $this->assertEquals([true, 'x', ['42', 'ip', 'user']], [$digits->has('42'), $digits->value('42'), $digits->partitions()], 'D2: uma partição só de dígitos é um nome (texto), e partitions() vem em ordem de bytes, não na de chegada');
        $this->assertTrue(str_contains($this->messageOf(static fn() => $digits->value('login')), '(it carries: 42, ip, user)'), 'D2: a mensagem lista as partições em ordem');
        $shown = print_r($context, true) . self::dump($context);
        $this->assertTrue(str_contains($shown, 'user') && !str_contains($shown, self::PLANTED) && !str_contains($shown, '90287163'), 'D2: var_dump() e print_r() mostram só as partições');
        foreach (['valor vazio' => ['ip' => ''], 'valor float' => ['ip' => 1.5], 'valor nulo' => ['ip' => null], 'partição em branco' => [' ' => 'x'], 'partição vazia' => ['' => 'x']] as $case => $values) {
            $e = $this->assertThrows(InvalidArgumentException::class, static fn() => new RateLimitContext($values), "D2: o contexto recusa {$case}");
            $this->assertFalse(str_contains($e->getMessage(), '1.5'), "D2: {$case}: a mensagem não cita o valor");
        }

        $catalogRule = new CatalogRateLimitRule('per_minute', 'rate_limit.verify', 'ip');
        $this->assertEquals(['per_minute', 'rate_limit.verify', 'ip'], [$catalogRule->name, $catalogRule->ruleType, $catalogRule->partition], 'D6: a regra do catálogo guarda o que recebeu');
        foreach ([['', 't', 'ip'], ['n', ' ', 'ip'], ['n', 't', '']] as $args) {
            $this->assertThrows(InvalidArgumentException::class, static fn() => new CatalogRateLimitRule(...$args), 'D6: a regra do catálogo recusa nome, tipo ou partição em branco');
        }
    }

    private function testDecisionAndException(): void
    {
        $allowed = new RateLimitDecision(true, 'p', 'a', 5, 60, 2, null, ['x']);
        $this->assertEquals([true, false, false, 3, ['x'], false], [$allowed->isAllowed(), $allowed->isDenied(), $allowed->isBan(), $allowed->remaining, $allowed->inactiveRules, $allowed->storeFailed], 'D5: decisão permitida');
        $denied = new RateLimitDecision(false, 'p', 'a', 5, 60, 7, 12);
        $this->assertEquals([false, true, false, 0, 12], [$denied->isAllowed(), $denied->isDenied(), $denied->isBan(), $denied->remaining, $denied->retryAfterSeconds], 'D5: recusa: o que resta nunca é negativo');
        $ban = new RateLimitDecision(false, 'p', 'b', 0, 60, 0);
        $this->assertEquals([true, 0, null], [$ban->isBan(), $ban->remaining, $ban->retryAfterSeconds], 'D5: banimento');
        $none = new RateLimitDecision(true, 'p');
        $this->assertEquals([null, null, null, null, null], [$none->rule, $none->limit, $none->windowSeconds, $none->current, $none->remaining], 'D5: sem números');
        $failed = new RateLimitDecision(false, 'p', storeFailed: true);
        $this->assertEquals([true, false], [$failed->storeFailed, $failed->isBan()], 'D5: falha do armazenamento não é banimento');
        $refused = [
            'números pela metade' => static fn() => new RateLimitDecision(true, 'p', 'a', 5),
            'números sem a regra' => static fn() => new RateLimitDecision(true, 'p', null, 5, 60, 2),
            'falha com números' => static fn() => new RateLimitDecision(false, 'p', 'a', 5, 60, 5, storeFailed: true),
            'espera numa permissão' => static fn() => new RateLimitDecision(true, 'p', 'a', 5, 60, 2, 10),
            'espera sem regra' => static fn() => new RateLimitDecision(false, 'p', retryAfterSeconds: 10),
            'espera 0' => static fn() => new RateLimitDecision(false, 'p', 'a', 5, 60, 5, 0),
            'espera além da janela' => static fn() => new RateLimitDecision(false, 'p', 'a', 5, 60, 5, 61),
            'espera num banimento' => static fn() => new RateLimitDecision(false, 'p', 'a', 0, 60, 0, 10),
            'limite negativo' => static fn() => new RateLimitDecision(true, 'p', 'a', -1, 60, 0),
            'janela 0' => static fn() => new RateLimitDecision(true, 'p', 'a', 1, 0, 0),
            'contagem negativa' => static fn() => new RateLimitDecision(true, 'p', 'a', 1, 60, -1),
            'desligada de outro tipo' => static fn() => new RateLimitDecision(true, 'p', inactiveRules: [1]),
        ];
        foreach ($refused as $case => $build) {
            $this->assertThrows(InvalidArgumentException::class, $build, "D5: a decisão recusa {$case}");
        }
        $this->assertEquals(60, (new RateLimitDecision(false, 'p', 'a', 5, 60, 5, 60))->retryAfterSeconds, 'D5: espera igual à janela vale');
        $second = new RateLimitDecision(false, 'p', 'a', 1, 1, 1, 1, [3 => 'x', 'k' => 'y']);
        $this->assertEquals([1, 1, ['x', 'y']], [$second->windowSeconds, $second->retryAfterSeconds, $second->inactiveRules], 'D5: a janela de 1 segundo vale (a fronteira), e as desligadas viram uma lista');

        $e = new RateLimitExceededException($denied);
        $this->assertTrue($e->getDecision() === $denied && $e->getRetryAfterSeconds() === 12, 'D5: a exceção leva a decisão');
        $this->assertEquals('Rate limit exceeded: policy "p", rule "a" (5 per 60 s, 7 counted); retry after 12 s.', $e->getMessage(), 'D5: a mensagem da recusa');
        $this->assertEquals('Rate limit exceeded: policy "p", rule "b" bans the operation (limit 0).', (new RateLimitExceededException($ban))->getMessage(), 'D5: a mensagem do banimento');
        $this->assertEquals('Rate limit of policy "p" could not be checked: the store failed and the policy denies on a store failure.', (new RateLimitExceededException($failed))->getMessage(), 'D5: a mensagem da falha');
        $this->assertEquals(null, (new RateLimitExceededException($ban))->getRetryAfterSeconds(), 'D5: banimento sem espera');
        $this->assertThrows(InvalidArgumentException::class, static fn() => new RateLimitExceededException($allowed), 'D5: a exceção recusa uma permissão');
    }

    // =====================================================================
    // D3: the key
    // =====================================================================

    private function testHasher(): void
    {
        $hasher = new HmacRateLimitKeyHasher(self::SECRET);
        $key = $hasher->key('auth.login', 'per_minute', 'login', self::PLANTED);
        $this->assertTrue(preg_match('/^[0-9a-f]{64}$/', $key) === 1 && strlen($key) === HmacRateLimitKeyHasher::KEY_LENGTH, 'D3: 64 caracteres hexadecimais');
        $expected = hash('sha256', "aspec.rate_limit.v1\n10:auth.login\n10:per_minute\n5:login\n" . hash_hmac('sha256', self::PLANTED, self::SECRET));
        $this->assertEquals($expected, $key, 'D3: a composição, derivada de novo aqui (presa: outra composição é outra versão)');
        $this->assertEquals($key, (new HmacRateLimitKeyHasher(self::SECRET))->key('auth.login', 'per_minute', 'login', self::PLANTED), 'D3: a mesma chave em outra instância');
        $variants = [
            $hasher->key('auth.login2', 'per_minute', 'login', self::PLANTED),
            $hasher->key('auth.login', 'per_hour', 'login', self::PLANTED),
            $hasher->key('auth.login', 'per_minute', 'ip', self::PLANTED),
            $hasher->key('auth.login', 'per_minute', 'login', self::PLANTED . 'x'),
            (new HmacRateLimitKeyHasher(self::SECRET . '!'))->key('auth.login', 'per_minute', 'login', self::PLANTED),
        ];
        $this->assertCount(6, array_unique([$key, ...$variants]), 'D3: política, regra, partição, valor e segredo mudam a chave');
        $this->assertTrue($hasher->key('ab', 'c', 'ip', 'v') !== $hasher->key('a', 'bc', 'ip', 'v') && $hasher->key('a', 'b:c', 'ip', 'v') !== $hasher->key('a:b', 'c', 'ip', 'v'), 'D3: o tamanho de cada parte separa as composições');
        $this->assertFalse(str_contains($key, bin2hex(self::PLANTED)) || str_contains($key, strtolower(self::PLANTED)), 'D3: o valor não está na chave');

        $normalized = new HmacRateLimitKeyHasher(self::SECRET, ['login' => static fn(string $v): string => mb_strtolower(trim($v))]);
        $this->assertEquals($normalized->key('p', 'r', 'login', 'alice'), $normalized->key('p', 'r', 'login', '  ALICE '), 'D3: o normalizador junta as grafias');
        $this->assertTrue($normalized->key('p', 'r', 'ip', 'alice') !== $normalized->key('p', 'r', 'ip', 'ALICE'), 'D3: só na partição dele');
        $this->assertEquals($hasher->key('p', 'r', 'login', 'alice'), $normalized->key('p', 'r', 'login', 'Alice'), 'D3: normalizado, é a chave do valor normalizado');
        foreach (['vazio' => static fn(string $v): string => '', 'inteiro' => static fn(string $v): int => 7] as $case => $normalizer) {
            $e = $this->assertThrows(InvalidArgumentException::class, static fn() => (new HmacRateLimitKeyHasher(self::SECRET, ['login' => $normalizer]))->key('p', 'r', 'login', self::PLANTED), "D3: normalizador que responde {$case}");
            $this->assertFalse(str_contains($e->getMessage(), self::PLANTED), "D3: normalizador {$case}: a mensagem não cita o valor");
            $this->assertEquals(sprintf('The normalizer of partition "login" must answer a non-empty string, %s given.', $case === 'vazio' ? 'an empty string' : 'int'), $e->getMessage(), "D3: normalizador {$case}: a mensagem diz o que ele respondeu");
        }
        $this->assertEquals(['normalizers' => ['42', 'login']], (new HmacRateLimitKeyHasher(self::SECRET, ['42' => static fn(string $v): string => $v, 'login' => static fn(string $v): string => $v]))->__debugInfo(), 'D3: __debugInfo() lista as partições como texto, também a só de dígitos');
        $this->assertThrows(InvalidArgumentException::class, static fn() => new HmacRateLimitKeyHasher(str_repeat('s', 15)), 'D3: segredo curto');
        $this->assertTrue(strlen((new HmacRateLimitKeyHasher(str_repeat('s', 16)))->key('p', 'r', 'ip', 'v')) === 64, 'D3: 16 bytes bastam');
        $this->assertThrows(InvalidArgumentException::class, static fn() => new HmacRateLimitKeyHasher(self::SECRET, ['login' => 'strtolower']), 'D3: normalizador que não é Closure');
        $shown = print_r($normalized, true) . self::dump($normalized);
        $this->assertTrue(str_contains($shown, 'login') && !str_contains($shown, self::SECRET), 'D3: o segredo nunca aparece');
        $e = $this->assertThrows(InvalidArgumentException::class, static fn() => new HmacRateLimitKeyHasher('short-secret'));
        $this->assertFalse(str_contains($e->getMessage(), 'short-secret'), 'D3: nem na recusa');
    }

    // =====================================================================
    // D4: the store battery
    // =====================================================================

    /**
     * @param Closure(): (IRateLimitStore&IRateLimitStoreRetention) $fresh A store with no counter
     */
    private function storeBattery(string $label, Closure $fresh): void
    {
        [$k, $k2, $k3] = self::keys(3);
        $s = $fresh();
        $got = [];
        for ($i = 0; $i < 4; $i++) {
            $got[] = $s->tryIncrement($k, 600, 60, 3);
        }
        $this->assertEquals([1, 2, 3, null], $got, "{$label}: tryIncrement() conta até o limite e depois recusa");
        $this->assertEquals(3, $s->count($k, 600), "{$label}: a recusa não contou");
        $this->assertEquals(4, $s->increment($k, 600, 60), "{$label}: increment() conta sem teto");
        $this->assertEquals([null, null, 5], [$s->tryIncrement($k, 600, 60, 3), $s->tryIncrement($k, 600, 60, 4), $s->tryIncrement($k, 600, 60, 6)], "{$label}: acima do limite recusa; um limite maior conta");
        $this->assertEquals([1, 5, 1], [$s->tryIncrement($k, 660, 60, 3), $s->count($k, 600), $s->count($k, 660)], "{$label}: outra janela é outro contador");
        $this->assertEquals([0, 1], [$s->count($k2, 600), $s->increment($k2, 600, 60)], "{$label}: outra chave é outro contador");
        $this->assertEquals([null, null, 0], [$s->tryIncrement($k3, 600, 60, 0), $s->tryIncrement($k3, 600, 60, 0), $s->count($k3, 600)], "{$label}: limite 0 recusa sem gravar");
        $this->assertEquals(self::rows([[$k, 600, 5, 660], [$k, 660, 1, 720], [$k2, 600, 1, 660]]), $s->counters(), "{$label}: as linhas, com o fim de cada janela");
        $this->assertEquals(2, $s->increment($k2, 600, 120), "{$label}: a mesma janela com outro comprimento");
        $this->assertEquals(720, self::find($s->counters(), $k2, 600)['expires_at'] ?? null, "{$label}: o fim acompanha o comprimento");
        $s->reset($k);
        $s->reset($k3);
        $this->assertEquals([0, 0, 2], [$s->count($k, 600), $s->count($k, 660), $s->count($k2, 600)], "{$label}: reset() apaga todas as janelas da chave, só dela");
        $this->assertEquals(1, $s->tryIncrement($k, 600, 60, 3), "{$label}: depois do reset, recomeça");

        // Retention
        [$ka, $kb, $kc] = self::keys(3, 'retention');
        $s = $fresh();
        $s->increment($ka, 0, 60);
        $s->increment($kb, 0, 60);
        $s->increment($kc, 30, 30);
        $s->increment($ka, 60, 60);
        $s->increment($kb, 100, 20);
        $this->assertEquals(0, $s->purgeBefore(self::at(60), 10), "{$label}: retenção: o fim igual ao instante fica (estritamente antes)");
        $this->assertEquals(2, $s->purgeBefore(self::at(60.5), 2), "{$label}: retenção: o limite do lote");
        $this->assertEquals(self::rows([[$ka, 60, 1, 120], [$kb, 100, 1, 120], [$kc, 30, 1, 60]]), $s->counters(), "{$label}: retenção: o fim mais cedo primeiro, empate pela chave");
        $this->assertEquals(1, $s->purgeBefore(self::at(60.5), 2), "{$label}: retenção: o resto do lote");
        $this->assertEquals(0, $s->purgeBefore(self::at(120), 2), "{$label}: retenção: 120 ainda não acabou antes de 120");
        $this->assertEquals([2, 0, []], [$s->purgeBefore(self::at(120.000001), 1000), $s->purgeBefore(self::at(10_000), 1000), $s->counters()], "{$label}: retenção: o microssegundo depois, e o resto");
        $s->increment($kb, 600, 60);
        $s->increment($ka, 600, 60);
        $s->increment($ka, 540, 120);
        $this->assertEquals([1, self::rows([[$ka, 600, 1, 660], [$kb, 600, 1, 660]])], [$s->purgeBefore(self::at(661), 1), $s->counters()], "{$label}: retenção: empate no fim, a chave e depois o início");
        // The same end and the same key: the earlier start first, whatever the order of the writes and the text of the key
        $s = $fresh();
        $s->increment('0-tie', 600, 60);
        $s->increment('0-tie', 540, 120);
        $this->assertEquals([1, self::rows([['0-tie', 600, 1, 660]])], [$s->purgeBefore(self::at(661), 1), $s->counters()], "{$label}: retenção: mesmo fim e mesma chave, o início mais cedo sai primeiro");
        // An instant with a fraction: a window ending at the next whole second has not ended yet
        $s = $fresh();
        [$kd] = self::keys(1, 'fraction');
        $s->increment($kd, 1, 60);
        $this->assertEquals([0, 1], [$s->purgeBefore(self::at(60.5)), $s->purgeBefore(self::at(61.5))], "{$label}: retenção: o fim 61 não acabou antes de 60,5; acabou antes de 61,5");
        // Keys of digits only (PHP would turn them into integers): text, in byte order
        $s = $fresh();
        $s->increment('2', 0, 60);
        $s->increment('10', 0, 60);
        $this->assertEquals(self::rows([['10', 0, 1, 60], ['2', 0, 1, 60]]), $s->counters(), "{$label}: chaves só de dígitos: texto, em ordem de bytes");
        $this->assertEquals([2, []], [$s->purgeBefore(self::at(61)), $s->counters()], "{$label}: retenção de chaves só de dígitos");

        // Arguments
        $bad = ['' => 'vazia', str_repeat('a', 65) => 'longa', 'a b' => 'com espaço', "chave-\u{e9}" => 'não ASCII', "a\tb" => 'com tab'];
        foreach ($bad as $key => $case) {
            foreach ([
                'tryIncrement' => static fn() => $s->tryIncrement((string) $key, 0, 60, 1),
                'increment' => static fn() => $s->increment((string) $key, 0, 60),
                'count' => static fn() => $s->count((string) $key, 0),
                'reset' => static fn() => $s->reset((string) $key),
            ] as $method => $call) {
                $e = $this->assertThrows(InvalidArgumentException::class, $call, "{$label}: {$method}() recusa a chave {$case}");
                $this->assertTrue($key === '' || !str_contains($e->getMessage(), (string) $key), "{$label}: {$method}(): a mensagem não cita a chave");
            }
        }
        $this->assertEquals(1, $s->tryIncrement(str_repeat('a', 64), 0, 60, 1), "{$label}: 64 caracteres cabem");
        foreach ([
            'início negativo' => static fn() => $s->tryIncrement($k, -1, 60, 1),
            'janela 0' => static fn() => $s->tryIncrement($k, 0, 0, 1),
            'limite negativo' => static fn() => $s->tryIncrement($k, 0, 60, -1),
            'increment com janela 0' => static fn() => $s->increment($k, 0, 0),
            'increment com início negativo' => static fn() => $s->increment($k, -60, 60),
            'count com início negativo' => static fn() => $s->count($k, -1),
            'purge com lote 0' => static fn() => $s->purgeBefore(self::at(0), 0),
        ] as $case => $call) {
            $this->assertThrows(InvalidArgumentException::class, $call, "{$label}: recusa {$case}");
        }
        $this->assertEquals('The limit must be at least 1, 0 given.', $this->messageOf(static fn() => $s->purgeBefore(self::at(0), 0)), "{$label}: o lote 0 é recusado pelo armazenamento, antes de qualquer SQL");
        [$ks] = self::keys(1, 'second');
        $this->assertEquals([1, null, 1], [$s->tryIncrement($ks, 0, 1, 1), $s->tryIncrement($ks, 0, 1, 1), $s->tryIncrement($ks, 1, 1, 1)], "{$label}: a janela de 1 segundo vale (a fronteira)");
    }

    /**
     * purgeBefore() without a limit: the batch of IRateLimitStoreRetention, 1000.
     *
     * @param Closure(int): void $fill Writes that many counters, all ended before 100
     */
    private function testDefaultBatch(string $label, IRateLimitStoreRetention&IRateLimitStore $store, Closure $fill): void
    {
        $fill(1001);
        $this->assertEquals([1000, 1, 0], [$store->purgeBefore(self::at(100)), $store->purgeBefore(self::at(100)), $store->purgeBefore(self::at(100))], "{$label}: retenção: o lote padrão é 1000");
    }

    /**
     * A random sequence of operations of the store against a model written apart; the transcript.
     *
     * @return list<string>
     */
    private function storeProperty(int $seed, IRateLimitStore&IRateLimitStoreRetention $store, int $steps): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $keys = self::keys(3, 'property');
        /** @var array<string, array{0: int, 1: int}> $model "key|start" => [hits, end] */
        $model = [];
        $transcript = [];
        $rows = static function (array $model): array {
            $rows = [];
            foreach ($model as $id => [$hits, $end]) {
                [$key, $start] = explode('|', $id);
                $rows[] = ['key' => $key, 'window_start' => (int) $start, 'hits' => $hits, 'expires_at' => $end];
            }
            usort($rows, static fn(array $a, array $b): int => strcmp($a['key'], $b['key']) ?: $a['window_start'] <=> $b['window_start']);

            return $rows;
        };
        for ($step = 0; $step < $steps; $step++) {
            $key = $keys[$random->getInt(0, 2)];
            $window = [60, 300][$random->getInt(0, 1)];
            $start = $window * $random->getInt(0, 3);
            $id = "{$key}|{$start}";
            $op = $random->getInt(0, 11);
            if ($op <= 4) {
                $limit = $random->getInt(0, 4);
                $hits = $model[$id][0] ?? 0;
                $expected = $limit === 0 || $hits >= $limit ? null : $hits + 1;
                if ($expected !== null) {
                    $model[$id] = [$expected, $start + $window];
                }
                $actual = $store->tryIncrement($key, $start, $window, $limit);
                $entry = ['try', $start, $window, $limit, $actual];
            } elseif ($op <= 6) {
                $expected = ($model[$id][0] ?? 0) + 1;
                $model[$id] = [$expected, $start + $window];
                $actual = $store->increment($key, $start, $window);
                $entry = ['inc', $start, $window, $actual];
            } elseif ($op <= 8) {
                $expected = $model[$id][0] ?? 0;
                $actual = $store->count($key, $start);
                $entry = ['count', $start, $actual];
            } elseif ($op === 9) {
                foreach (array_keys($model) as $existing) {
                    if (str_starts_with($existing, $key . '|')) {
                        unset($model[$existing]);
                    }
                }
                $store->reset($key);
                $expected = $actual = null;
                $entry = ['reset'];
            } elseif ($op === 10) {
                $before = $random->getInt(0, 1300) + ($random->getInt(0, 1) === 1 ? 0.5 : 0.0);
                $limit = $random->getInt(1, 3);
                $ended = array_values(array_filter($rows($model), static fn(array $row): bool => $row['expires_at'] < $before));
                usort($ended, static fn(array $a, array $b): int => $a['expires_at'] <=> $b['expires_at'] ?: strcmp($a['key'], $b['key']) ?: $a['window_start'] <=> $b['window_start']);
                foreach (array_slice($ended, 0, $limit) as $row) {
                    unset($model[$row['key'] . '|' . $row['window_start']]);
                }
                $expected = min($limit, count($ended));
                $actual = $store->purgeBefore(self::at($before), $limit);
                $entry = ['purge', $before, $limit, $actual];
            } else {
                $expected = $rows($model);
                $actual = $store->counters();
                $entry = ['rows', count($actual)];
            }
            $this->assertEquals($expected, $actual, sprintf('D8: semente %d, passo %d (%s): o armazenamento responde como o modelo', $seed, $step, json_encode($entry)));
            $transcript[] = json_encode($entry);
        }
        $this->assertEquals($rows($model), $store->counters(), "D8: semente {$seed}: no fim, as linhas do modelo");

        return $transcript;
    }

    // =====================================================================
    // D5: the verifier
    // =====================================================================

    private function testTwoPhases(): void
    {
        $this->now = self::T0 + 10;
        $store = new InMemoryRateLimitStore();
        $limiter = $this->limiter($store);
        $hasher = new HmacRateLimitKeyHasher(self::SECRET);
        $policy = new RateLimitPolicy('p', [new RateLimitRule('a', 2, 60, 'ip'), new RateLimitRule('b', 5, 3600, 'ip')], RateLimitStoreFailure::Deny);
        $ctx = new RateLimitContext(['ip' => '203.0.113.1']);
        $count = fn(string $rule, int $window): int => $store->count($hasher->key('p', $rule, 'ip', '203.0.113.1'), self::T0 - (self::T0 % $window));
        $this->assertEquals([true, 'a', 2, 60, 1, 1, null], self::tuple($limiter->check($policy, $ctx)), 'D5: as duas passando: a de menos sobra');
        $this->assertEquals([1, 1], [$count('a', 60), $count('b', 3600)], 'D5: as duas passando contam as duas');
        $limiter->check($policy, $ctx);
        $this->assertEquals([false, 'a', 2, 60, 2, 0, 50], self::tuple($limiter->check($policy, $ctx)), 'D5: a esgotada recusa, com a espera até a virada');
        $limiter->check($policy, $ctx);
        $this->assertEquals([2, 2], [$count('a', 60), $count('b', 3600)], 'D5: a regra estourada não gasta a outra');

        // The other way round: the second rule exhausted does not spend the first
        $policy2 = new RateLimitPolicy('p', [new RateLimitRule('a', 5, 60, 'ip'), new RateLimitRule('b', 1, 3600, 'ip')], RateLimitStoreFailure::Deny);
        $store2 = new InMemoryRateLimitStore();
        $limiter2 = $this->limiter($store2);
        $limiter2->check($policy2, $ctx);
        $this->assertEquals([false, 'b', 1, 3600, 1, 0, 3590], self::tuple($limiter2->check($policy2, $ctx)), 'D5: a segunda esgotada recusa');
        $this->assertEquals(1, $store2->count($hasher->key('p', 'a', 'ip', '203.0.113.1'), self::T0), 'D5: e não gasta a primeira');

        // A rule that refuses in the second phase: the rules before it stay counted
        $inner = new InMemoryRateLimitStore();
        $keyB = $hasher->key('p', 'b', 'ip', '203.0.113.1');
        $race = new class ($inner, $keyB) implements IRateLimitStore {
            public bool $armed = false;

            public function __construct(private readonly InMemoryRateLimitStore $inner, private readonly string $key)
            {
            }

            public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int
            {
                if ($this->armed && $key === $this->key) {
                    $this->armed = false;
                    $this->inner->tryIncrement($key, $windowStart, $windowSeconds, $limit);   // another caller took the last one
                }

                return $this->inner->tryIncrement($key, $windowStart, $windowSeconds, $limit);
            }

            public function increment(string $key, int $windowStart, int $windowSeconds): int
            {
                return $this->inner->increment($key, $windowStart, $windowSeconds);
            }

            public function count(string $key, int $windowStart): int
            {
                return $this->inner->count($key, $windowStart);
            }

            public function reset(string $key): void
            {
                $this->inner->reset($key);
            }
        };
        $limiter3 = $this->limiter($race);
        $limiter3->check($policy2 = new RateLimitPolicy('p', [new RateLimitRule('a', 5, 60, 'ip'), new RateLimitRule('b', 2, 3600, 'ip')], RateLimitStoreFailure::Deny), $ctx);
        $race->armed = true;
        $this->assertEquals([false, 'b', 2, 3600, 2, 0, 3590], self::tuple($limiter3->check($policy2, $ctx)), 'D5: a regra que recusa na segunda fase (corrida) faz a recusa');
        $this->assertEquals([2, 2], [$inner->count($hasher->key('p', 'a', 'ip', '203.0.113.1'), self::T0), $inner->count($keyB, self::T0)], 'D5: as que contaram antes ficam contadas; a da corrida, no limite');
        // ... and the rules after it are not counted: the check stops at the refusal
        $policy3 = new RateLimitPolicy('p', [new RateLimitRule('a', 5, 60, 'ip'), new RateLimitRule('b', 3, 3600, 'ip'), new RateLimitRule('c', 5, 60, 'ip')], RateLimitStoreFailure::Deny);
        $race->armed = true;
        $this->assertEquals([false, 'b', 3, 3600, 3, 0, 3590], self::tuple($limiter3->check($policy3, $ctx)), 'D5: com três regras, a do meio recusa na segunda fase');
        $this->assertEquals([3, 3, 0], [$inner->count($hasher->key('p', 'a', 'ip', '203.0.113.1'), self::T0), $inner->count($keyB, self::T0), $inner->count($hasher->key('p', 'c', 'ip', '203.0.113.1'), self::T0)], 'D5: a de antes contou; a de depois da recusa não');

        // The rule a denial names: a ban first, then the window that turns last, then the first of the policy
        $two = new RateLimitPolicy('p', [new RateLimitRule('m', 1, 60, 'ip'), new RateLimitRule('h', 1, 3600, 'ip'), new RateLimitRule('h2', 1, 3600, 'ip')], RateLimitStoreFailure::Deny);
        $limiter4 = $this->limiter(new InMemoryRateLimitStore());
        $limiter4->check($two, $ctx);
        $this->assertEquals([false, 'h', 1, 3600, 1, 0, 3590], self::tuple($limiter4->check($two, $ctx)), 'D5: duas no limite: a que vira por último; empate, a primeira');
        $banned = new RateLimitPolicy('p', [new RateLimitRule('h', 1, 3600, 'ip'), new RateLimitRule('m', 1, 60, 'ip'), new RateLimitRule('ban', 0, 60, 'ip')], RateLimitStoreFailure::Deny);
        $limiter4->check($banned, $ctx);
        $this->assertEquals([false, 'ban', 0, 60, 0, 0, null], self::tuple($limiter4->check($banned, $ctx)), 'D5: o banimento antes de todas');
        $this->assertEquals([false, 'ban', 0, 60, 0, 0, null], self::tuple($this->limiter(new InMemoryRateLimitStore())->check($banned, $ctx)), 'D5: o banimento recusa já a primeira, sem contar');
    }

    private function testWindows(): void
    {
        $store = new InMemoryRateLimitStore();
        $limiter = $this->limiter($store);
        $policy = new RateLimitPolicy('w', [new RateLimitRule('per_minute', 2, 60, 'ip')], RateLimitStoreFailure::Deny);
        $ctx = new RateLimitContext(['ip' => '203.0.113.2']);
        $this->now = self::T0 + 119;   // the last second of the window [T0 + 60, T0 + 120)
        $limiter->check($policy, $ctx);
        $limiter->check($policy, $ctx);
        $this->assertEquals([false, 'per_minute', 2, 60, 2, 0, 1], self::tuple($limiter->check($policy, $ctx)), 'D1: no último segundo da janela, a espera é 1 s');
        $this->now = self::T0 + 120;   // the first second of the next one
        $this->assertEquals([true, 'per_minute', 2, 60, 1, 1, null], self::tuple($limiter->check($policy, $ctx)), 'D1: o primeiro segundo da seguinte é outro contador');
        $this->assertEquals([[self::T0 + 60, 2], [self::T0 + 120, 1]], array_map(static fn(array $row): array => [$row['window_start'], $row['hits']], $store->counters()), 'D1: dois contadores');
        $limiter->check($policy, $ctx);
        $this->assertEquals(60, $limiter->check($policy, $ctx)->retryAfterSeconds, 'D1: no primeiro segundo, a espera é a janela inteira');
        $this->now = self::T0 + 165;
        $this->assertEquals(15, $limiter->check($policy, $ctx)->retryAfterSeconds, 'D1: a espera exata até a virada');
        // The double around the turn: the limit at the end of one window and again at the start of the next one
        $double = $this->limiter(new InMemoryRateLimitStore());
        $allowed = 0;
        foreach ([self::T0 + 239, self::T0 + 239, self::T0 + 239, self::T0 + 240, self::T0 + 240, self::T0 + 240] as $at) {
            $this->now = $at;
            $allowed += $double->check($policy, $ctx)->allowed ? 1 : 0;
        }
        $this->assertEquals(4, $allowed, 'D1: a janela fixa admite o dobro do limite em torno da virada (documentado)');
        // A clock in float seconds: the whole second below it (T0 + 59.7 is the last second of the window [T0, T0 + 60))
        $floatStore = new InMemoryRateLimitStore();
        $float = new RateLimiter($floatStore, new HmacRateLimitKeyHasher(self::SECRET), new InMemoryRateLimitErrorReporter(), static fn(): float => self::T0 + 59.7);
        $once = new RateLimitPolicy('w', [new RateLimitRule('per_minute', 1, 60, 'ip')], RateLimitStoreFailure::Deny);
        $float->check($once, $ctx);
        $this->assertEquals([false, 'per_minute', 1, 60, 1, 0, 1], self::tuple($float->check($once, $ctx)), 'D5: relógio em float: o segundo de baixo, a espera de 1 s');
        $this->assertEquals([self::T0], array_column($floatStore->counters(), 'window_start'), 'D5: relógio em float: a janela que começa em T0, não a seguinte');

        // The ban
        $ban = new RateLimitPolicy('ban', [new RateLimitRule('blocked', 0, 3600, 'ip')], RateLimitStoreFailure::Allow);
        $banStore = new InMemoryRateLimitStore();
        $decision = $this->limiter($banStore)->check($ban, $ctx);
        $this->assertEquals([false, true, null, 0, 0], [$decision->allowed, $decision->isBan(), $decision->retryAfterSeconds, $decision->current, count($banStore->counters())], 'D1: o banimento recusa sem espera e sem gravar');
        $e = $this->assertThrows(RateLimitExceededException::class, fn() => $this->limiter($banStore)->checkOrThrow($ban, $ctx), 'D5: checkOrThrow() no banimento');
        $this->assertEquals([null, true], [$e->getRetryAfterSeconds(), str_contains($e->getMessage(), 'bans')], 'D5: a exceção do banimento');
        $this->assertTrue($this->limiter($banStore)->checkOrThrow(new RateLimitPolicy('ok', [new RateLimitRule('r', 1, 60, 'ip')], RateLimitStoreFailure::Deny), $ctx)->allowed, 'D5: checkOrThrow() devolve a permissão');
    }

    private function testStatusConsumeAndReset(): void
    {
        $this->now = self::T0 + 30;
        $store = new InMemoryRateLimitStore();
        $limiter = $this->limiter($store);
        $policy = new RateLimitPolicy('s', [new RateLimitRule('a', 3, 60, 'ip'), new RateLimitRule('b', 10, 3600, 'user')], RateLimitStoreFailure::Deny);
        $ctx = new RateLimitContext(['ip' => '203.0.113.3', 'user' => 'u-1']);
        $this->assertEquals([true, 'a', 3, 60, 0, 3, null], self::tuple($limiter->status($policy, $ctx)), 'D5: status() sem nada contado');
        $this->assertEquals([], $store->counters(), 'D5: status() não grava');
        for ($i = 1; $i <= 2; $i++) {
            $this->assertEquals([true, 'a', 3, 60, $i, 3 - $i, null], self::tuple($limiter->consume($policy, $ctx)), "D5: consume() {$i}: o status depois de contar");
        }
        $this->assertEquals([false, 'a', 3, 60, 3, 0, 30], self::tuple($limiter->consume($policy, $ctx)), 'D5: consume() que chega ao limite responde a recusa da próxima');
        $this->assertEquals([false, 'a', 3, 60, 7, 0, 30], self::tuple($this->consumeTimes($limiter, $policy, $ctx, 4)), 'D5: consume() conta sem teto');
        $this->assertEquals([false, 'a', 3, 60, 7, 0, 30], self::tuple($limiter->status($policy, $ctx)), 'D5: status() vê o que consume() contou');
        $this->assertEquals([false, 'a', 3, 60, 7, 0, 30], self::tuple($limiter->check($policy, $ctx)), 'D5: check() recusa sem contar');
        $other = new RateLimitContext(['ip' => '203.0.113.4', 'user' => 'u-1']);
        $this->assertEquals([true, 'a', 3, 60, 1, 2, null], self::tuple($limiter->check($policy, $other)), 'D5: outro IP tem o seu contador; o usuário é o mesmo');
        $this->assertEquals(8, $store->count((new HmacRateLimitKeyHasher(self::SECRET))->key('s', 'b', 'user', 'u-1'), self::T0), 'D5: a regra do usuário somou os dois IPs');
        $limiter->reset($policy, $ctx);
        $this->assertEquals([true, 'a', 3, 60, 0, 3, null], self::tuple($limiter->status($policy, $ctx)), 'D5: reset() apaga os contadores do contexto');
        $this->assertEquals([true, 'a', 3, 60, 1, 2, null], self::tuple($limiter->status($policy, $other)), 'D5: o outro IP ficou');
        $this->now = self::T0 + 90;
        $this->assertEquals([true, 'a', 3, 60, 0, 3, null], self::tuple($limiter->status($policy, $other)), 'D5: na janela seguinte, nada contado');
    }

    private function consumeTimes(RateLimiter $limiter, RateLimitPolicy $policy, RateLimitContext $ctx, int $times): RateLimitDecision
    {
        for ($i = 1; $i < $times; $i++) {
            $limiter->consume($policy, $ctx);
        }

        return $limiter->consume($policy, $ctx);
    }

    private function testConfiguration(): void
    {
        $calls = [];
        $spy = $this->spyStore($calls);
        $limiter = $this->limiter($spy);
        $policy = new RateLimitPolicy('cfg', [new RateLimitRule('by_ip', 3, 60, 'ip'), new RateLimitRule('by_login', 3, 60, 'login')], RateLimitStoreFailure::Allow);
        $ctx = new RateLimitContext(['ip' => self::PLANTED]);
        foreach (['check', 'checkOrThrow', 'status', 'consume', 'reset'] as $method) {
            $e = $this->assertThrows(RateLimitConfigurationException::class, static fn() => $limiter->{$method}($policy, $ctx), "D2: {$method}() com a partição ausente é erro de configuração");
            $this->assertEquals('Rule "by_login" of rate limit policy "cfg" partitions by "login", which the context does not carry (it carries: ip).', $e->getMessage(), "D2: {$method}(): a mensagem nomeia regra, política e partições, nunca o valor");
        }
        $this->assertEquals([], $calls, 'D2: nada foi lido nem gravado (nem as regras antes dela)');
        $this->assertTrue(str_contains($this->messageOf(static fn() => $limiter->check($policy, new RateLimitContext())), 'it carries: none'), 'D2: contexto vazio');

        $long = new class implements IRateLimitKeyHasher {
            public function key(string $policy, string $rule, string $partition, string $value): string
            {
                return str_repeat('k', 65);
            }
        };
        $e = $this->assertThrows(RateLimitConfigurationException::class, fn() => (new RateLimiter($spy, $long, new InMemoryRateLimitErrorReporter()))->check($policy, $ctx->with('login', 'x')), 'D3: o hasher que responde uma chave inválida é erro de configuração, não falha do armazenamento');
        $this->assertTrue(str_contains($e->getMessage(), '"by_ip"') && !str_contains($e->getMessage(), str_repeat('k', 65)), 'D3: a mensagem nomeia a regra, sem a chave');
        $this->assertEquals([], $calls, 'D3: nada lido nem gravado');

        $off = new RateLimitPolicy('off', [], RateLimitStoreFailure::Deny, ['a', 'b']);
        foreach (['check', 'status', 'consume'] as $method) {
            $this->assertEquals([true, null, null, null, null, null, null, ['a', 'b'], false], self::tuple($limiter->{$method}($off, new RateLimitContext()), true), "D6: {$method}() de uma política só de regras desligadas permite e diz por quê");
        }
        $limiter->reset($off, new RateLimitContext());
        $this->assertEquals([], $calls, 'D6: sem regra que limita, nada é lido nem gravado');
        $mixed = new RateLimitPolicy('mixed', [new RateLimitRule('a', 1, 60, 'ip')], RateLimitStoreFailure::Deny, ['b']);
        $this->assertEquals([true, ['b']], [$limiter->check($mixed, $ctx)->allowed, $limiter->check($mixed, $ctx)->inactiveRules], 'D6: a decisão lista as desligadas');
        $mixedBan = new RateLimitPolicy('mixed', [new RateLimitRule('a', 0, 60, 'ip')], RateLimitStoreFailure::Deny, ['b']);
        $this->assertEquals([false, ['b']], [$limiter->check($mixedBan, $ctx)->allowed, $limiter->check($mixedBan, $ctx)->inactiveRules], 'D6: também na recusa');
    }

    private function testStoreFailures(): void
    {
        $calls = [];
        $failing = $this->failingStore($calls, 'all');
        $policies = [
            'Deny' => new RateLimitPolicy('fails.deny', [new RateLimitRule('a', 3, 60, 'ip')], RateLimitStoreFailure::Deny, ['off']),
            'Allow' => new RateLimitPolicy('fails.allow', [new RateLimitRule('a', 3, 60, 'ip')], RateLimitStoreFailure::Allow, ['off']),
        ];
        $ctx = new RateLimitContext(['ip' => self::PLANTED]);
        foreach ($policies as $case => $policy) {
            $reporter = new InMemoryRateLimitErrorReporter();
            $limiter = new RateLimiter($failing, new HmacRateLimitKeyHasher(self::SECRET), $reporter, fn(): int => $this->now);
            $allowed = $case === 'Allow';
            foreach (['check', 'status', 'consume'] as $method) {
                $this->assertEquals([$allowed, null, null, null, null, null, null, ['off'], true], self::tuple($limiter->{$method}($policy, $ctx), true), "D5: {$method}() com o armazenamento falhando segue {$case}");
            }
            $this->assertCount(3, $reporter->entries(), "D5: {$case}: toda falha reportada");
            foreach ($reporter->entries() as $entry) {
                $this->assertTrue($entry['policy'] === $policy->name && $entry['error'] instanceof RateLimitStoreException, "D5: {$case}: o relatório nomeia a política e leva a falha");
            }
            if ($allowed) {
                $this->assertTrue($limiter->checkOrThrow($policy, $ctx)->storeFailed, 'D5: Allow: checkOrThrow() não lança');
            } else {
                $e = $this->assertThrows(RateLimitExceededException::class, static fn() => $limiter->checkOrThrow($policy, $ctx), 'D5: Deny: checkOrThrow() lança');
                $this->assertTrue($e->getDecision()->storeFailed && $e->getRetryAfterSeconds() === null, 'D5: Deny: a exceção diz que o armazenamento falhou');
            }
            $this->assertThrows(RateLimitStoreException::class, static fn() => $limiter->reset($policy, $ctx), "D5: {$case}: reset() lança a falha");
            $this->assertCount(5, $reporter->entries(), "D5: {$case}: e a reporta");
        }

        // A failure in the second phase, after a read that worked
        $phase2 = $this->failingStore($calls, 'tryIncrement');
        $reporter = new InMemoryRateLimitErrorReporter();
        $limiter = new RateLimiter($phase2, new HmacRateLimitKeyHasher(self::SECRET), $reporter, fn(): int => $this->now);
        $this->assertEquals([true, true, 1], [$limiter->check($policies['Allow'], $ctx)->storeFailed, $limiter->check($policies['Allow'], $ctx)->allowed, count($reporter->entries()) - 1], 'D5: a falha na segunda fase também segue a política e é reportada');
        $this->assertFalse($limiter->check($policies['Deny'], $ctx)->allowed, 'D5: Deny na segunda fase');

        // A reporter that fails changes nothing
        $broken = new class implements IRateLimitErrorReporter {
            public int $calls = 0;

            public function report(string $policy, Throwable $error): void
            {
                $this->calls++;
                throw new RuntimeException('the logger is down');
            }
        };
        $limiter = new RateLimiter($failing, new HmacRateLimitKeyHasher(self::SECRET), $broken, fn(): int => $this->now);
        $this->assertEquals([true, false], [$limiter->check($policies['Allow'], $ctx)->allowed, $limiter->check($policies['Deny'], $ctx)->allowed], 'D5: um relator que falha não muda a decisão');
        $this->assertEquals(2, $broken->calls, 'D5: e foi chamado');
        $this->assertThrows(RateLimitStoreException::class, static fn() => $limiter->reset($policies['Deny'], $ctx), 'D5: reset() lança a falha do armazenamento, não a do relator');
    }

    // =====================================================================
    // D6: the policy from the rule catalog
    // =====================================================================

    private function testCatalog(): void
    {
        $this->now = self::T0 + 5;
        $rules = static fn(int $minute, array $extra = []): InMemoryRuleCatalog => new InMemoryRuleCatalog([
            new RuleDefinition('RL_MINUTE', 'per minute', 'rate_limit.minute', intValue: $minute, scope: 'site', parameters: ['window_seconds' => 60]),
            new RuleDefinition('RL_HOUR', 'per hour', 'rate_limit.hour', intValue: 20, scope: 'site', parameters: ['window_seconds' => 3600], active: false),
            ...$extra,
        ]);
        $definition = [new CatalogRateLimitRule('per_minute', 'rate_limit.minute', 'ip'), new CatalogRateLimitRule('per_hour', 'rate_limit.hour', 'ip')];
        $policy = (new CatalogRateLimitPolicyProvider($rules(5)))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow);
        $this->assertEquals(['verify', [['per_minute', 5, 60, 'ip']], ['per_hour'], RateLimitStoreFailure::Allow], [$policy->name, array_map(static fn(RateLimitRule $r): array => [$r->name, $r->limit, $r->windowSeconds, $r->partition], $policy->rules), $policy->inactiveRules, $policy->onStoreFailure], 'D6: Active dá o limite e a janela; Inactive não limita');

        $store = new InMemoryRateLimitStore();
        $limiter = $this->limiter($store);
        $ctx = new RateLimitContext(['ip' => '203.0.113.5']);
        for ($i = 0; $i < 3; $i++) {
            $limiter->check($policy, $ctx);
        }
        $this->assertEquals([true, 'per_minute', 5, 60, 3, 2, null, ['per_hour'], false], self::tuple($limiter->status($policy, $ctx), true), 'D6: a decisão diz que per_hour está desligada');
        $lower = (new CatalogRateLimitPolicyProvider($rules(4)))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow);
        $this->assertEquals([true, 'per_minute', 4, 60, 3, 1, null], self::tuple($limiter->status($lower, $ctx)), 'D6: mudar o limite no catálogo não zera o contador');
        $this->assertEquals([false, 'per_minute', 3, 60, 3, 0, 55], self::tuple($limiter->check((new CatalogRateLimitPolicyProvider($rules(3)))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow), $ctx)), 'D6: o limite menor recusa já');
        $this->assertEquals(0, (new CatalogRateLimitPolicyProvider($rules(0)))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow)->rules[0]->limit, 'D6: 0 no catálogo é banimento');

        // The plan's own limit, a scenario, through the cache
        $gold = new RuleDefinition('RL_MINUTE_GOLD', 'per minute, gold', 'rate_limit.minute', intValue: 50, scope: 'site', parameters: ['window_seconds' => 60, 'plan_code' => 'gold']);
        $this->assertEquals(50, (new CatalogRateLimitPolicyProvider($rules(5, [$gold])))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow, null, ['plan_code' => 'gold'])->rules[0]->limit, 'D6: o plano com limite próprio, sem código');
        $this->assertEquals(5, (new CatalogRateLimitPolicyProvider($rules(5, [$gold])))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow, null, ['plan_code' => 'silver'])->rules[0]->limit, 'D6: outro plano fica com a genérica');
        $night = new RuleDefinition('RL_MINUTE_NIGHT', 'per minute at night', 'rate_limit.minute', intValue: 2, scope: 'site', scenario: 'night', parameters: ['window_seconds' => 60]);
        $this->assertEquals([2, 5], [
            (new CatalogRateLimitPolicyProvider($rules(5, [$night])))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow, 'night')->rules[0]->limit,
            (new CatalogRateLimitPolicyProvider($rules(5, [$night])))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow)->rules[0]->limit,
        ], 'D6: o cenário segue o catálogo');
        if (interface_exists(CacheInterface::class)) {
            $cached = CachedRuleCatalog::decorate($rules(5), new ArrayCache());
            $through = (new CatalogRateLimitPolicyProvider($cached))->policy('verify', 'site', $definition, RateLimitStoreFailure::Allow);
            $this->assertEquals([[['per_minute', 5, 60, 'ip']], ['per_hour']], [array_map(static fn(RateLimitRule $r): array => [$r->name, $r->limit, $r->windowSeconds, $r->partition], $through->rules), $through->inactiveRules], 'D6: através do cache, a mesma política');
        }

        // Missing
        $e = $this->assertThrows(RateLimitPolicyMissingException::class, static fn() => (new CatalogRateLimitPolicyProvider($rules(5)))->policy('download', 'site', [new CatalogRateLimitRule('per_minute', 'rate_limit.download', 'ip')], RateLimitStoreFailure::Deny, 'night'), 'D6: Missing');
        $this->assertInstanceOf(RateLimitConfigurationException::class, $e, 'D6: Missing é um erro de configuração');
        $this->assertEquals(['download', 'per_minute', 'rate_limit.download', 'site', 'night'], [$e->getPolicy(), $e->getRule(), $e->getRuleType(), $e->getScope(), $e->getScenario()], 'D6: o que faltou');
        $this->assertEquals('Rate limit policy "download": rule "per_minute" has no rule of type "rate_limit.download" in the catalog for scope "site" and scenario "night", active or switched off; the operation must be refused.', $e->getMessage(), 'D6: a mensagem');
        $this->assertFalse(str_contains((new RateLimitPolicyMissingException('p', 'r', 't', 's'))->getMessage(), 'scenario'), 'D6: sem cenário, a mensagem não fala dele');
        $this->assertThrows(RateLimitPolicyMissingException::class, static fn() => (new CatalogRateLimitPolicyProvider($rules(5)))->policy('verify', 'other_site', $definition, RateLimitStoreFailure::Deny), 'D6: outro escopo: Missing');

        // A rule switched on without its numbers, never a default
        $bad = [
            'sem valor inteiro' => [null, ['window_seconds' => 60], 'which is empty'],
            'valor negativo' => [-1, ['window_seconds' => 60], 'which is -1'],
            'sem janela' => [5, [], 'which is missing'],
            'janela em texto' => [5, ['window_seconds' => '60'], 'which is a string'],
            'janela 0' => [5, ['window_seconds' => 0], 'which is 0'],
            'janela float' => [5, ['window_seconds' => 60.0], 'which is a float'],
        ];
        foreach ($bad as $case => [$value, $parameters, $what]) {
            $catalog = new InMemoryRuleCatalog([new RuleDefinition('RL_BAD', 'bad', 'rate_limit.bad', intValue: $value, scope: 'site', parameters: $parameters)]);
            $e = $this->assertThrows(RateLimitConfigurationException::class, static fn() => (new CatalogRateLimitPolicyProvider($catalog))->policy('bad', 'site', [new CatalogRateLimitRule('r', 'rate_limit.bad', 'ip')], RateLimitStoreFailure::Deny), "D6: regra ligada {$case} recusada");
            $this->assertTrue(!$e instanceof RateLimitPolicyMissingException && str_contains($e->getMessage(), $what) && str_contains($e->getMessage(), '"RL_BAD"'), "D6: {$case}: a mensagem diz o quê: " . $e->getMessage());
        }
        $notState = new class implements IRuleCatalog {
            public function findRules(string $scope, ?string $scenario = null, array $filters = []): array
            {
                return [];
            }

            public function findDocumentRules(string $scope, ?string $scenario = null): array
            {
                return [];
            }

            public function findRuleByCode(string $code): ?\Antevemus\ASpecification\Contracts\Engine\IRuleDefinition
            {
                return null;
            }
        };
        $this->assertThrows(InvalidArgumentException::class, static fn() => new CatalogRateLimitPolicyProvider($notState), 'D6: um catálogo sem IRuleStateCatalog é recusado');
        $this->assertThrows(InvalidArgumentException::class, static fn() => (new CatalogRateLimitPolicyProvider($rules(5)))->policy('verify', 'site', ['per_minute'], RateLimitStoreFailure::Deny), 'D6: entrada que não é CatalogRateLimitRule');
        $this->assertThrows(InvalidArgumentException::class, static fn() => (new CatalogRateLimitPolicyProvider($rules(5)))->policy('verify', 'site', [], RateLimitStoreFailure::Deny), 'D6: política sem regras');
        $this->assertThrows(InvalidArgumentException::class, static fn() => (new CatalogRateLimitPolicyProvider($rules(5)))->policy('verify', 'site', [$definition[0], $definition[0]], RateLimitStoreFailure::Deny), 'D6: regra repetida');

        // A rule switched off before an active one does not hide it; a window of 1 second is valid
        $offFirst = new InMemoryRuleCatalog([
            new RuleDefinition('RL_HOUR', 'per hour', 'rate_limit.hour', intValue: 20, scope: 'site', parameters: ['window_seconds' => 3600], active: false),
            new RuleDefinition('RL_SECOND', 'per second', 'rate_limit.second', intValue: 2, scope: 'site', parameters: ['window_seconds' => 1]),
        ]);
        $burst = (new CatalogRateLimitPolicyProvider($offFirst))->policy('burst', 'site', [new CatalogRateLimitRule('per_hour', 'rate_limit.hour', 'ip'), new CatalogRateLimitRule('per_second', 'rate_limit.second', 'ip')], RateLimitStoreFailure::Deny);
        $this->assertEquals([[['per_second', 2, 1, 'ip']], ['per_hour']], [array_map(static fn(RateLimitRule $r): array => [$r->name, $r->limit, $r->windowSeconds, $r->partition], $burst->rules), $burst->inactiveRules], 'D6: a desligada primeiro não esconde a ligada depois dela; a janela de 1 segundo vale');
    }

    // =====================================================================
    // D7: the login that waits longer
    // =====================================================================

    private function testLoginWaitsLonger(): void
    {
        $store = new InMemoryRateLimitStore();
        $limiter = $this->limiter($store, new HmacRateLimitKeyHasher(self::SECRET, ['login' => static fn(string $v): string => mb_strtolower(trim($v))]));
        $policy = new RateLimitPolicy('auth.login', [
            new RateLimitRule('five_in_5_minutes', 5, 300, 'login'),
            new RateLimitRule('ten_in_an_hour', 10, 3600, 'login'),
            new RateLimitRule('twenty_in_a_day', 20, 86400, 'login'),
        ], RateLimitStoreFailure::Deny);
        $attempt = function (string $login, bool $right) use ($limiter, $policy): string {
            $ctx = new RateLimitContext(['login' => $login]);
            $status = $limiter->status($policy, $ctx);
            if (!$status->allowed) {
                return 'wait ' . $status->retryAfterSeconds;
            }
            if ($right) {
                return 'welcome';
            }
            $limiter->consume($policy, $ctx);

            return 'wrong';
        };
        $snapshot = static fn(): array => array_map(static fn(array $row): int => $row['hits'], $store->counters());
        $this->now = self::T0;
        $log = [];
        for ($i = 0; $i < 5; $i++) {
            $log[] = $attempt('Alice', false);
        }
        $this->assertEquals(['wrong', 'wrong', 'wrong', 'wrong', 'wrong'], $log, 'D7: cinco falhas');
        $counted = $snapshot();
        $waits = [];
        foreach ([10, 20, 60, 150, 299] as $at) {
            $this->now = self::T0 + $at;
            $waits[] = $attempt(['alice', 'ALICE', ' alice'][$at % 3], $at === 150);
        }
        $this->assertEquals(['wait 290', 'wait 280', 'wait 240', 'wait 150', 'wait 1'], $waits, 'D7: a espera corre, e tentar durante ela (até com a senha certa) não a aumenta');
        $this->assertEquals($counted, $snapshot(), 'D7: as tentativas recusadas não contaram');
        $this->now = self::T0 + 300;
        $this->assertEquals('welcome', $attempt('alice', true), 'D7: depois da espera, a senha certa entra');
        $this->assertEquals($counted, $snapshot(), 'D7: e a certa não conta');
        for ($i = 0; $i < 5; $i++) {
            $attempt('alice', false);
        }
        $this->assertEquals('wait 3300', $attempt('alice', false), 'D7: mais cinco falhas na hora: a espera cresce até o fim da hora');
        $this->now = self::T0 + 3000;
        $this->assertEquals('wait 600', $attempt('alice', false), 'D7: a espera longa corre, sem crescer');
        $this->now = self::T0 + 3600;
        for ($i = 0; $i < 5; $i++) {
            $attempt('alice', false);
        }
        $this->now = self::T0 + 3900;
        for ($i = 0; $i < 5; $i++) {
            $attempt('alice', false);
        }
        $this->assertEquals('wait 82500', $attempt('alice', false), 'D7: vinte falhas no dia: a espera vai até o fim do dia');
        $this->assertEquals([false, 'twenty_in_a_day', 20, 86400, 20, 0, 82500], self::tuple($limiter->status($policy, new RateLimitContext(['login' => 'ALICE']))), 'D7: os vinte do dia, contados só nas falhas');
        $this->assertEquals('wrong', $attempt('bob', false), 'D7: outro login tem os seus contadores');
        $this->now = self::T0 + 86400;
        $this->assertEquals('welcome', $attempt('alice', true), 'D7: no dia seguinte, tudo recomeça');
    }

    // =====================================================================
    // D8: the property of the verifier
    // =====================================================================

    /**
     * Random checks, statuses, consumptions, resets and moves of the clock over two policies, against a model written
     * apart; the transcript.
     *
     * @return list<string>
     */
    private function limiterProperty(int $seed, IRateLimitStore $store, int $steps, ?string $label): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $policies = [
            'p1' => new RateLimitPolicy('p1', [new RateLimitRule('a', $random->getInt(1, 3), 60, 'ip'), new RateLimitRule('b', $random->getInt(2, 6), 300, 'ip')], RateLimitStoreFailure::Deny),
            'p2' => new RateLimitPolicy('p2', [new RateLimitRule('c', $random->getInt(0, 2), 120, 'user'), new RateLimitRule('d', $random->getInt(1, 4), 3600, 'ip')], RateLimitStoreFailure::Allow),
        ];
        $limiter = $this->limiter($store);
        $this->now = self::T0 + $random->getInt(0, 3599);
        /** @var array<string, int> $state "policy|rule|value|start" => hits */
        $state = [];
        $transcript = [];
        for ($step = 0; $step < $steps; $step++) {
            $roll = $random->getInt(0, 13);
            if ($roll >= 12) {
                $this->now += $random->getInt(0, $roll === 13 ? 900 : 90);
                $transcript[] = 'clock ' . ($this->now - self::T0);
                continue;
            }
            $op = $roll <= 5 ? 'check' : ($roll <= 7 ? 'status' : ($roll <= 10 ? 'consume' : 'reset'));
            $name = $random->getInt(0, 1) === 0 ? 'p1' : 'p2';
            $policy = $policies[$name];
            $values = ['ip' => ['198.51.100.1', '198.51.100.2'][$random->getInt(0, 1)], 'user' => ['u-1', 'u-2'][$random->getInt(0, 1)]];
            $context = new RateLimitContext($values);

            // The model: what the decision must be, written apart from the implementation
            $now = $this->now;
            $counters = [];
            foreach ($policy->rules as $rule) {
                $start = intdiv($now, $rule->windowSeconds) * $rule->windowSeconds;
                $counters[] = ['name' => $rule->name, 'limit' => $rule->limit, 'window' => $rule->windowSeconds, 'end' => $start + $rule->windowSeconds, 'id' => "{$name}|{$rule->name}|{$values[$rule->partition]}|{$start}", 'prefix' => "{$name}|{$rule->name}|{$values[$rule->partition]}|"];
            }
            if ($op === 'reset') {
                foreach ($counters as $counter) {
                    foreach (array_keys($state) as $id) {
                        if (str_starts_with($id, $counter['prefix'])) {
                            unset($state[$id]);
                        }
                    }
                }
                $limiter->reset($policy, $context);
                $transcript[] = "reset {$name}";
                $this->totals[$label ?? '-']['reset'] = ($this->totals[$label ?? '-']['reset'] ?? 0) + 1;
                continue;
            }
            if ($op === 'consume') {
                foreach ($counters as $counter) {
                    $state[$counter['id']] = ($state[$counter['id']] ?? 0) + 1;
                }
            }
            $over = [];
            foreach ($counters as $i => $counter) {
                if (($state[$counter['id']] ?? 0) >= $counter['limit']) {
                    $over[] = $i;
                }
            }
            if ($over !== []) {
                usort($over, static fn(int $x, int $y): int => ($counters[$y]['limit'] === 0) <=> ($counters[$x]['limit'] === 0) ?: $counters[$y]['end'] <=> $counters[$x]['end'] ?: $x <=> $y);
                $c = $counters[$over[0]];
                $hits = $state[$c['id']] ?? 0;
                $expected = [false, $c['name'], $c['limit'], $c['window'], $hits, max(0, $c['limit'] - $hits), $c['limit'] === 0 ? null : $c['end'] - $now];
            } else {
                if ($op === 'check') {
                    foreach ($counters as $counter) {
                        $state[$counter['id']] = ($state[$counter['id']] ?? 0) + 1;
                    }
                }
                $best = null;
                foreach ($counters as $counter) {
                    $left = $counter['limit'] - ($state[$counter['id']] ?? 0);
                    if ($best === null || $left < $best[0]) {
                        $best = [$left, $counter];
                    }
                }
                $c = $best[1];
                $expected = [true, $c['name'], $c['limit'], $c['window'], $state[$c['id']] ?? 0, $best[0], null];
            }

            $decision = $limiter->{$op}($policy, $context);
            $this->assertEquals($expected, self::tuple($decision), sprintf('D8: semente %d, passo %d: %s de %s em +%d s responde como o modelo', $seed, $step, $op, $name, $now - self::T0));
            $this->assertTrue($decision->inactiveRules === [] && !$decision->storeFailed, 'D8: sem desligadas nem falha');
            $transcript[] = "{$op} {$name} " . json_encode($expected);
            if ($label !== null) {
                $key = $decision->allowed ? 'allowed' : 'denied';
                $this->totals[$label][$key] = ($this->totals[$label][$key] ?? 0) + 1;
                if (count($over) > 1) {
                    $this->totals[$label]['denied by two rules'] = ($this->totals[$label]['denied by two rules'] ?? 0) + 1;
                }
                if ($decision->isBan()) {
                    $this->totals[$label]['ban'] = ($this->totals[$label]['ban'] ?? 0) + 1;
                }
            }
        }

        return $transcript;
    }

    // =====================================================================
    // D3/D8: the value of a partition is never stored nor quoted
    // =====================================================================

    /**
     * @param Closure(IRateLimitStore): string $dump Everything the store holds, as text
     */
    private function testRawValueNeverStored(string $label, IRateLimitStore $store, Closure $dump): void
    {
        $this->now = self::T0 + 42;
        $texts = [];
        $policy = new RateLimitPolicy('raw', [new RateLimitRule('by_ip', 2, 60, 'ip'), new RateLimitRule('by_login', 3, 3600, 'login')], RateLimitStoreFailure::Deny);
        $ctx = new RateLimitContext(['ip' => self::PLANTED, 'login' => strtoupper(self::PLANTED)]);
        $hasher = new HmacRateLimitKeyHasher(self::SECRET, ['login' => static fn(string $v): string => strtolower($v)]);
        $reporter = new InMemoryRateLimitErrorReporter();
        $limiter = new RateLimiter($store, $hasher, $reporter, fn(): int => $this->now);
        $decisions = [$limiter->check($policy, $ctx), $limiter->consume($policy, $ctx), $limiter->status($policy, $ctx), $limiter->check($policy, $ctx)];
        $e = $this->assertThrows(RateLimitExceededException::class, static fn() => $limiter->checkOrThrow($policy, $ctx), "{$label}: a recusa");
        $texts[] = $e->getMessage();
        $texts[] = (string) $e;
        $texts[] = $this->messageOf(static fn() => $limiter->check($policy, new RateLimitContext(['ip' => self::PLANTED])));
        $texts[] = $this->messageOf(static fn() => new RateLimitContext(['ip' => self::PLANTED, 'bad' => 1.5]));
        $texts[] = print_r($ctx, true) . self::dump($ctx) . print_r($hasher, true);
        foreach ($decisions as $decision) {
            $texts[] = var_export($decision, true) . json_encode($decision) . serialize($decision);
        }
        $failing = new RateLimiter($this->failingStore($ignored, 'all'), $hasher, $reporter, fn(): int => $this->now);
        $failing->check($policy, $ctx);
        foreach ($reporter->entries() as $entry) {
            $texts[] = $entry['policy'] . ' ' . $entry['error']->getMessage() . ' ' . $entry['error'];
        }
        $stored = $dump($store);
        $this->assertTrue(strlen($stored) > 100 && str_contains($stored, $hasher->key('raw', 'by_ip', 'ip', self::PLANTED)), "{$label}: o despejo do armazenamento tem as chaves");
        foreach ([...$texts, $stored] as $i => $text) {
            foreach ([self::PLANTED, strtolower(self::PLANTED), strtoupper(self::PLANTED), bin2hex(self::PLANTED), base64_encode(self::PLANTED)] as $form) {
                $this->assertFalse(stripos($text, $form) !== false, "{$label}: texto {$i}: o valor cru não aparece");
            }
        }

        // The negative control: a hasher that keeps the value puts it in the store
        $identity = new class implements IRateLimitKeyHasher {
            public function key(string $policy, string $rule, string $partition, string $value): string
            {
                return substr("{$rule[3]}:{$value}", 0, 64);
            }
        };
        (new RateLimiter($store, $identity, $reporter, fn(): int => $this->now))->check($policy, $ctx);
        $this->assertTrue(str_contains($dump($store), self::PLANTED), "{$label}: controle negativo: com um hasher identidade, o valor plantado aparece no armazenamento");
    }

    // =====================================================================
    // The databases
    // =====================================================================

    /**
     * @param Closure(): PDO $connect
     * @param array<int, list<string>> $stores Transcripts of the store property in memory, by seed
     * @param array<int, list<string>> $limiters Transcripts of the verifier property in memory, by seed
     * @param list<int> $seeds
     */
    private function runDatabase(string $label, string $family, Closure $connect, array $stores, array $limiters, int $steps, array $seeds): void
    {
        $pdo = $connect();
        self::resetSchema($pdo);
        $this->storeBattery($label, static function () use ($pdo): PdoRateLimitStore {
            self::resetSchema($pdo);

            return new PdoRateLimitStore($pdo);
        });
        foreach ($seeds as $seed) {
            self::resetSchema($pdo);
            $this->assertEquals($stores[$seed], $this->storeProperty($seed, new PdoRateLimitStore($pdo), $steps), "D8: {$label}: semente {$seed}: a transcrição do armazenamento é a da memória");
            self::resetSchema($pdo);
            $this->assertEquals($limiters[$seed], $this->limiterProperty($seed, new PdoRateLimitStore($pdo), $steps, null), "D8: {$label}: semente {$seed}: a transcrição do verificador é a da memória");
        }
        self::resetSchema($pdo);
        $this->testRawValueNeverStored($label, new PdoRateLimitStore($pdo), static function () use ($pdo): string {
            $text = '';
            foreach ($pdo->query('SELECT * FROM rate_limit_counter')->fetchAll(PDO::FETCH_NUM) as $row) {
                $text .= implode('|', array_map('strval', $row)) . "\n";
            }

            return $text;
        });
        $this->testPdoSpecifics($label, $family, $pdo);
    }

    private function testPdoSpecifics(string $label, string $family, PDO $pdo): void
    {
        self::resetSchema($pdo);
        foreach ([
            'tabela' => static fn() => new PdoRateLimitStore($pdo, 'bad name'),
            'tabela vazia' => static fn() => new PdoRateLimitStore($pdo, ''),
            'esquema' => static fn() => new PdoRateLimitStore($pdo, 'rate_limit_counter', 'bad-schema'),
            'coluna desconhecida' => static fn() => new PdoRateLimitStore($pdo, columns: ['key' => 'k']),
            'coluna inválida' => static fn() => new PdoRateLimitStore($pdo, columns: ['hits' => 'hits; DROP']),
            'coluna de outro tipo' => static fn() => new PdoRateLimitStore($pdo, columns: ['hits' => 7]),
        ] as $case => $build) {
            $this->assertThrows(InvalidArgumentException::class, $build, "{$label}: recusa {$case}");
        }
        $this->assertEquals([
            'Rate limit column "hits; DROP" (canonical hits) is not a plain SQL identifier.',
            'Rate limit column "int" (canonical hits) is not a plain SQL identifier.',
        ], [
            $this->messageOf(static fn() => new PdoRateLimitStore($pdo, columns: ['hits' => 'hits; DROP'])),
            $this->messageOf(static fn() => new PdoRateLimitStore($pdo, columns: ['hits' => 7])),
        ], "{$label}: a mensagem da coluna inválida nomeia o nome dado, ou o tipo quando não é texto");
        $default = new PdoRateLimitStore($pdo);
        $this->assertEquals(['rate_limit_counter', array_combine(PdoRateLimitStore::COLUMNS, PdoRateLimitStore::COLUMNS), true], [$default->getTable(), $default->getColumns(), $default->getPdo() === $pdo], "{$label}: os padrões");
        $this->assertEquals('aspec.rate_limit_counter', (new PdoRateLimitStore($pdo, schema: 'aspec'))->getTable(), "{$label}: o esquema qualifica a tabela");

        // The column map
        $pdo->exec('DROP TABLE IF EXISTS m54_counter');
        $pdo->exec('CREATE TABLE m54_counter (rl_key VARCHAR(64) NOT NULL, rl_start BIGINT NOT NULL, rl_hits INTEGER NOT NULL, rl_end BIGINT NOT NULL, note VARCHAR(10), CONSTRAINT pk_m54_counter PRIMARY KEY (rl_key, rl_start))');
        $mapped = new PdoRateLimitStore($pdo, 'm54_counter', '', ['counter_key' => 'rl_key', 'window_start' => 'rl_start', 'hits' => 'rl_hits', 'expires_at' => 'rl_end']);
        [$k] = self::keys(1, 'map');
        $this->assertEquals([1, 2, null, 3, 3], [$mapped->tryIncrement($k, 60, 60, 2), $mapped->tryIncrement($k, 60, 60, 2), $mapped->tryIncrement($k, 60, 60, 2), $mapped->increment($k, 60, 60), $mapped->count($k, 60)], "{$label}: o mapa de colunas");
        $this->assertEquals([self::rows([[$k, 60, 3, 120]]), 1, 0], [$mapped->counters(), $mapped->purgeBefore(self::at(121)), (int) $pdo->query('SELECT COUNT(*) FROM m54_counter')->fetchColumn()], "{$label}: o mapa na retenção");
        $mapped->increment($k, 0, 60);
        $mapped->reset($k);
        $this->assertEquals(0, (int) $pdo->query('SELECT COUNT(*) FROM m54_counter')->fetchColumn(), "{$label}: o mapa no reset");
        $pdo->exec('DROP TABLE m54_counter');

        // A missing table: the SQLSTATE, never the driver message nor the key
        $absent = new PdoRateLimitStore($pdo, 'm54_absent');
        foreach ([
            'tryIncrement' => ['try increment', static fn() => $absent->tryIncrement($k, 0, 60, 1)],
            'increment' => ['increment', static fn() => $absent->increment($k, 0, 60)],
            'count' => ['count', static fn() => $absent->count($k, 0)],
            'reset' => ['reset', static fn() => $absent->reset($k)],
            'purgeBefore' => ['purge', static fn() => $absent->purgeBefore(self::at(0))],
            'counters' => ['read', static fn() => $absent->counters()],
        ] as $method => [$operation, $call]) {
            $e = $this->assertThrows(RateLimitStoreException::class, $call, "{$label}: {$method}() sem a tabela");
            $message = $e->getMessage();
            $this->assertTrue(
                $e->getSqlState() !== null && !$e->isIntegrityViolation() && str_contains($message, 'm54_absent') && str_contains($message, 'driver message is not repeated')
                    && !str_contains($message, $k) && stripos($message, 'no such table') === false && stripos($message, 'does not exist') === false && stripos($message, "doesn't exist") === false,
                "{$label}: {$method}(): o SQLSTATE, sem a mensagem do driver nem a chave: {$message}"
            );
            $this->assertEquals(
                sprintf('Rate limit statement failed: %s on m54_absent (SQLSTATE %s, driver code %s). The driver message is not repeated.', $operation, $e->getSqlState(), $e->getDriverCode() ?? 'null'),
                $message,
                "{$label}: {$method}(): a mensagem nomeia a operação e traz o SQLSTATE e o código do driver"
            );
        }
        $this->assertTrue((new RateLimitStoreException('x', '23505', '7'))->isIntegrityViolation() && !(new RateLimitStoreException('x'))->isIntegrityViolation(), 'a violação de integridade pelo SQLSTATE');

        // Purge in chunks: more counters than one DELETE takes
        $total = PdoRateLimitStore::PURGE_CHUNK * 2 + 7;
        $pdo->beginTransaction();
        $insert = $pdo->prepare('INSERT INTO rate_limit_counter (counter_key, window_start, hits, expires_at) VALUES (?, ?, 1, ?)');
        for ($i = 0; $i < $total; $i++) {
            $insert->execute([sprintf('chunk-%05d', $i), 0, 60 + ($i % 3)]);
        }
        $pdo->commit();
        $this->assertEquals([$total - 3, 3], [$default->purgeBefore(self::at(100), $total - 3), $default->purgeBefore(self::at(100), $total)], "{$label}: a retenção em pedaços de " . PdoRateLimitStore::PURGE_CHUNK);

        // Inside a transaction of the caller, an increment commits with its writes
        self::resetSchema($pdo);
        $pdo->beginTransaction();
        $this->assertEquals([1, 2], [$default->tryIncrement($k, 0, 60, 5), $default->tryIncrement($k, 0, 60, 5)], "{$label}: dentro de uma transação (savepoint solto)");
        $pdo->rollBack();
        $this->assertEquals(0, $default->count($k, 0), "{$label}: e desfeito com ela");

        // purgeBefore() without a limit
        self::resetSchema($pdo);
        $this->testDefaultBatch($label, $default, static function (int $count) use ($pdo): void {
            $pdo->beginTransaction();
            $insert = $pdo->prepare('INSERT INTO rate_limit_counter (counter_key, window_start, hits, expires_at) VALUES (?, ?, 1, ?)');
            for ($i = 0; $i < $count; $i++) {
                $insert->execute([sprintf('batch-%05d', $i), 0, 60 + ($i % 3)]);
            }
            $pdo->commit();
        });

        // The attributes of the connection belong to the caller: the store answers the same under any of them
        foreach ([
            'PDO::ATTR_CASE em maiúsculas' => [PDO::ATTR_CASE, PDO::CASE_UPPER, PDO::CASE_NATURAL],
            'PDO::ATTR_STRINGIFY_FETCHES' => [PDO::ATTR_STRINGIFY_FETCHES, true, false],
        ] as $case => [$attribute, $value, $restore]) {
            self::resetSchema($pdo);
            $pdo->setAttribute($attribute, $value);
            try {
                $answers = [$default->tryIncrement($k, 0, 60, 2), $default->tryIncrement($k, 0, 60, 2), $default->tryIncrement($k, 0, 60, 2), $default->increment($k, 0, 60), $default->count($k, 0), $default->increment('9', 60, 60)];
                $answers[] = $default->counters();
                $answers[] = $default->purgeBefore(self::at(61));
                $answers[] = $default->counters();
                $this->assertEquals(
                    [1, 2, null, 3, 3, 1, self::rows([[$k, 0, 3, 60], ['9', 60, 1, 120]]), 1, self::rows([['9', 60, 1, 120]])],
                    $answers,
                    "{$label}: com {$case}, as mesmas respostas, os números como int e as chaves como texto"
                );
            } finally {
                $pdo->setAttribute($attribute, $restore);
            }
        }
    }

    /**
     * The increment statement by statement, over a SQLite connection in memory that records every statement and lets the
     * test act before one: the row that appears or vanishes between two statements, the bounded rounds, the savepoints
     * (each of its own name, released), a SAVEPOINT that fails, and the failures the driver reports in other shapes.
     */
    private function testPdoProtocol(): void
    {
        $pdo = self::recordingSqlite();
        $store = new PdoRateLimitStore($pdo);
        [$k1, $k2, $k3, $k4, $k5] = self::keys(5, 'protocol');
        $row = static fn(string $key): string => sprintf("INSERT INTO rate_limit_counter (counter_key, window_start, hits, expires_at) VALUES ('%s', 0, 1, 60)", $key);
        $counts = [
            'tryIncrement' => static fn(string $key): ?int => $store->tryIncrement($key, 0, 60, 5),
            'increment' => static fn(string $key): ?int => $store->increment($key, 0, 60),
        ];

        // The row appears between the UPDATE that found nothing and the read (another caller inserted it): below the
        // limit, the UPDATE runs again and counts in it
        foreach ($counts as $method => $count) {
            self::resetSchema($pdo);
            $pdo->onPrepare = static function (string $sql) use ($pdo, $row, $k1): void {
                if (str_starts_with($sql, 'SELECT hits FROM rate_limit_counter')) {
                    $pdo->onPrepare = null;
                    $pdo->exec($row($k1));
                }
            };
            $this->assertEquals([2, 2], [$count($k1), $store->count($k1, 0)], "PDO: {$method}(): a linha que outro inseriu entre o UPDATE e a leitura, abaixo do limite: conta nela");
        }

        // The row vanishes between the UPDATE that counted and its read (another caller reset it): the operation was
        // counted, the answer is 1
        foreach ($counts as $method => $count) {
            self::resetSchema($pdo);
            $pdo->exec($row($k2));
            $pdo->onPrepare = static function (string $sql) use ($pdo): void {
                if (str_starts_with($sql, 'SELECT hits FROM rate_limit_counter')) {
                    $pdo->onPrepare = null;
                    $pdo->exec('DELETE FROM rate_limit_counter');
                }
            };
            $this->assertEquals([1, 0], [$count($k2), $store->count($k2, 0)], "PDO: {$method}(): a linha apagada entre o UPDATE que contou e a leitura: responde 1");
        }

        // A row that vanishes before every UPDATE and appears before every INSERT: MAX_ROUNDS rounds, then the failure
        self::resetSchema($pdo);
        $pdo->statements = [];
        $pdo->onPrepare = static function (string $sql) use ($pdo, $row, $k3): void {
            if (str_starts_with($sql, 'UPDATE rate_limit_counter')) {
                $pdo->exec('DELETE FROM rate_limit_counter');
            } elseif (str_starts_with($sql, 'INSERT INTO rate_limit_counter')) {
                $pdo->exec($row($k3));
            }
        };
        $e = $this->assertThrows(RateLimitStoreException::class, static fn() => $store->tryIncrement($k3, 0, 60, 5), 'PDO: a linha que muda a cada rodada');
        $pdo->onPrepare = null;
        $inserts = count(array_filter($pdo->statements, static fn(string $sql): bool => str_contains($sql, 'VALUES (:counter_key')));
        $this->assertEquals(
            [16, 16, 'Rate limit statement failed: try increment on rate_limit_counter gave up after 16 rounds, the counter changing under every one.'],
            [PdoRateLimitStore::MAX_ROUNDS, $inserts, $e->getMessage()],
            'PDO: desiste depois de exatamente MAX_ROUNDS rodadas, cada uma com o seu INSERT'
        );

        // Inside a transaction of the caller: each INSERT in a savepoint of its own name, released right after it (a
        // transaction that counts many keys does not pile up savepoints, and MySQL never replaces one of them)
        self::resetSchema($pdo);
        $pdo->statements = [];
        $pdo->beginTransaction();
        $this->assertEquals([1, 1, 2], [$store->tryIncrement($k4, 0, 60, 5), $store->tryIncrement($k5, 0, 60, 5), $store->tryIncrement($k4, 0, 60, 5)], 'PDO: três incrementos numa transação');
        $pdo->commit();
        $savepoints = array_values(array_filter($pdo->statements, static fn(string $sql): bool => str_contains($sql, 'SAVEPOINT')));
        $this->assertTrue(
            count($savepoints) === 4 && preg_match('/^SAVEPOINT (aspec_rate_limit_\d+)$/', $savepoints[0], $first) === 1 && preg_match('/^SAVEPOINT (aspec_rate_limit_\d+)$/', $savepoints[2], $second) === 1
                && $first[1] !== $second[1] && $savepoints[1] === 'RELEASE SAVEPOINT ' . $first[1] && $savepoints[3] === 'RELEASE SAVEPOINT ' . $second[1],
            'PDO: um savepoint de nome próprio por INSERT, solto logo depois: ' . json_encode($savepoints)
        );

        // A SAVEPOINT that fails (ERRMODE_SILENT: exec() answers false) is a failure of the store, never skipped
        self::resetSchema($pdo);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $pdo->failExec = 'SAVEPOINT ';
        $pdo->fakeError = ['HY000', 5, 'database is locked near "SECRET"'];
        $pdo->beginTransaction();
        try {
            $e = $this->assertThrows(RateLimitStoreException::class, static fn() => $store->tryIncrement($k4, 0, 60, 5), 'PDO: o SAVEPOINT que falha');
            $this->assertTrue($e->getSqlState() === 'HY000' && $e->getDriverCode() === '5' && !str_contains($e->getMessage(), 'SECRET'), 'PDO: o SAVEPOINT que falha: o SQLSTATE e o código, sem a mensagem do driver: ' . $e->getMessage());
        } finally {
            $pdo->rollBack();
            $pdo->failExec = null;
            $pdo->fakeError = null;
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
        $this->assertEquals(0, $store->count($k4, 0), 'PDO: o SAVEPOINT que falha: nada contado');

        // What the driver reports, in every shape: the SQLSTATE and the driver code apart, the driver message never
        foreach ([
            'SQLSTATE vazio' => [['', 7, 'SECRET'], null, null, '7'],
            'sem a mensagem do driver' => [['HY000', 10], null, 'HY000', '10'],
            'só o SQLSTATE, no código da exceção' => [null, '08006', '08006', null],
            'nada' => [null, null, null, null],
        ] as $case => [$info, $code, $state, $driverCode]) {
            $pdo->onPrepare = static function (string $sql) use ($pdo, $info, $code): void {
                $pdo->onPrepare = null;
                $e = $code === null ? new PDOException('SECRET') : new class ('SECRET', $code) extends PDOException {
                    public function __construct(string $message, string $code)
                    {
                        parent::__construct($message);
                        $this->code = $code;
                    }
                };
                $e->errorInfo = $info;
                throw $e;
            };
            $e = $this->assertThrows(RateLimitStoreException::class, static fn() => $store->count($k4, 0), "PDO: o driver relata {$case}");
            $this->assertEquals(
                [$state, $driverCode, sprintf('Rate limit statement failed: count on rate_limit_counter (SQLSTATE %s, driver code %s). The driver message is not repeated.', $state ?? 'unknown', $driverCode ?? 'unknown')],
                [$e->getSqlState(), $e->getDriverCode(), $e->getMessage()],
                "PDO: o driver relata {$case}: o SQLSTATE e o código, cada um no seu lugar"
            );
        }

        // A violation reported with the SQLSTATE as a number (a decorated PDO) is still the race of the first insertion
        self::resetSchema($pdo);
        $pdo->onPrepare = static function (string $sql) use ($pdo, $row, $k5): void {
            if (str_starts_with($sql, 'INSERT INTO rate_limit_counter')) {
                $pdo->onPrepare = null;
                $pdo->exec($row($k5));
                $e = new PDOException('UNIQUE constraint failed: SECRET');
                $e->errorInfo = [23000, 19, 'UNIQUE constraint failed: SECRET'];
                throw $e;
            }
        };
        $this->assertEquals([2, 2], [$store->tryIncrement($k5, 0, 60, 5), $store->count($k5, 0)], 'PDO: a violação com o SQLSTATE em número ainda leva ao UPDATE');
    }

    /**
     * Two connections racing for the first insertion of a counter, and the savepoint inside a transaction of the caller.
     *
     * @param Closure(): Module50HookPdo $hooked
     * @param Closure(): PDO $connect
     */
    private function testRaces(string $label, string $family, Closure $hooked, Closure $connect): void
    {
        $first = $hooked();
        $second = $connect();
        self::resetSchema($first);
        $first->exec('DROP TABLE IF EXISTS m54_note');
        $first->exec('CREATE TABLE m54_note (id INTEGER NOT NULL, CONSTRAINT pk_m54_note PRIMARY KEY (id))');
        $mine = new PdoRateLimitStore($first);
        $theirs = new PdoRateLimitStore($second);
        [$k1, $k2, $k3, $k4] = self::keys(4, 'race');

        $first->before('INSERT INTO rate_limit_counter', function () use ($theirs, $k1): void {
            $this->assertEquals(1, $theirs->tryIncrement($k1, 0, 60, 5), 'a outra conexão insere primeiro');
        });
        $this->assertEquals([2, 2], [$mine->tryIncrement($k1, 0, 60, 5), $theirs->count($k1, 0)], "{$label}: a corrida da primeira inserção: a violação da chave leva ao UPDATE, nada perdido");
        $first->before('INSERT INTO rate_limit_counter', function () use ($theirs, $k2): void {
            $this->assertEquals(1, $theirs->tryIncrement($k2, 0, 60, 1), 'a outra conexão toma a única');
        });
        $this->assertEquals([null, 1], [$mine->tryIncrement($k2, 0, 60, 1), $theirs->count($k2, 0)], "{$label}: o limite vale também na corrida da primeira inserção");

        // Inside a transaction of the caller: the savepoint keeps it going. SQLite serializes the writers of a database, and
        // on MySQL and MariaDB the UPDATE of this transaction holds a lock on the absent row, so there the other INSERT would
        // wait for this commit: the row appears through this same connection, inside the savepoint, which the violation
        // rolls back with it (the increment then inserts again: 1). On PostgreSQL the other connection inserts and commits
        // in the middle (2).
        $inside = $family === 'pgsql' ? $theirs : new PdoRateLimitStore($first);
        $first->beginTransaction();
        $first->exec('INSERT INTO m54_note (id) VALUES (1)');
        $first->before('INSERT INTO rate_limit_counter', function () use ($inside, $k3): void {
            $this->assertEquals(1, $inside->tryIncrement($k3, 0, 60, 5), 'a outra insere primeiro, durante a transação');
        });
        $this->assertEquals($family === 'pgsql' ? 2 : 1, $mine->tryIncrement($k3, 0, 60, 5), "{$label}: dentro de uma transação, a corrida");
        $first->exec('INSERT INTO m54_note (id) VALUES (2)');
        $first->commit();
        $this->assertEquals([2, $family === 'pgsql' ? 2 : 1], [(int) $second->query('SELECT COUNT(*) FROM m54_note')->fetchColumn(), $theirs->count($k3, 0)], "{$label}: a transação de quem chamou seguiu e confirmou");

        // An INSERT that fails for another reason propagates, and the transaction still goes on
        $first->beginTransaction();
        $first->before('INSERT INTO rate_limit_counter', static function (): void {
            $e = new PDOException('disk I/O error near "SECRET"');
            $e->errorInfo = ['HY000', 10, 'disk I/O error near "SECRET"'];
            throw $e;
        });
        $e = $this->assertThrows(RateLimitStoreException::class, static fn() => $mine->tryIncrement($k4, 0, 60, 5), "{$label}: outra falha do INSERT");
        $this->assertTrue($e->getSqlState() === 'HY000' && $e->getDriverCode() === '10' && !$e->isIntegrityViolation() && !str_contains($e->getMessage(), 'SECRET') && !str_contains($e->getMessage(), $k4), "{$label}: com o SQLSTATE, sem a mensagem do driver: " . $e->getMessage());
        $first->exec('INSERT INTO m54_note (id) VALUES (3)');
        $first->commit();
        $this->assertEquals([3, 0], [(int) $second->query('SELECT COUNT(*) FROM m54_note')->fetchColumn(), $theirs->count($k4, 0)], "{$label}: o savepoint desfeito, a transação seguiu");

        // A connection in ERRMODE_SILENT (the error mode belongs to the caller): a statement that fails is told by its
        // return, never taken for a success
        [$k5, $k6] = self::keys(2, 'race-silent');
        $first->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        try {
            $first->before('INSERT INTO rate_limit_counter', function () use ($theirs, $k5): void {
                $this->assertEquals(1, $theirs->tryIncrement($k5, 0, 60, 5), 'a outra conexão insere primeiro (silencioso)');
            });
            $this->assertEquals([2, 2], [$mine->tryIncrement($k5, 0, 60, 5), $theirs->count($k5, 0)], "{$label}: em ERRMODE_SILENT, a violação da chave na corrida leva ao UPDATE, nada perdido");
            $silentAbsent = new PdoRateLimitStore($first, 'm54_absent');
            foreach (['count' => static fn() => $silentAbsent->count($k6, 0), 'increment' => static fn() => $silentAbsent->increment($k6, 0, 60), 'purgeBefore' => static fn() => $silentAbsent->purgeBefore(self::at(0))] as $method => $call) {
                $e = $this->assertThrows(RateLimitStoreException::class, $call, "{$label}: em ERRMODE_SILENT, {$method}() sem a tabela falha");
                $this->assertTrue($e->getSqlState() !== null && !$e->isIntegrityViolation(), "{$label}: em ERRMODE_SILENT, {$method}(): o SQLSTATE do driver: " . $e->getMessage());
            }
        } finally {
            $first->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }
        $first->exec('DROP TABLE m54_note');
    }

    /** The SQLite file in WAL: the races of two connections and the processes. */
    private function testSqliteFile(): void
    {
        $path = sys_get_temp_dir() . '/aspec069-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $connect = static function () use ($path): PDO {
                $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $pdo->exec('PRAGMA busy_timeout = 10000');

                return $pdo;
            };
            $wal = $connect();
            $this->assertEquals('wal', strtolower((string) $wal->query('PRAGMA journal_mode = WAL')->fetchColumn()), 'SQLite em WAL');
            $hooked = static function () use ($path): Module50HookPdo {
                $pdo = new Module50HookPdo('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $pdo->exec('PRAGMA busy_timeout = 10000');

                return $pdo;
            };
            $this->testRaces('SQLite (arquivo, WAL)', 'sqlite', $hooked, $connect);
            $this->testConcurrency('SQLite (arquivo, WAL)', ['sqlite:' . $path, '', ''], $connect);
        } finally {
            foreach (['', '-wal', '-shm'] as $suffix) {
                @unlink($path . $suffix);
            }
        }
    }

    /**
     * The concurrency proof: PROCESSES PHP processes call tryIncrement() ATTEMPTS times each on one counter of LIMIT; the
     * processes together never count more than the limit. The negative control, a read-then-write store, fails it.
     *
     * @param array{string, string, string} $dsn DSN, user, password
     * @param Closure(): PDO $connect
     */
    private function testConcurrency(string $label, array $dsn, Closure $connect): void
    {
        $pdo = $connect();
        self::resetSchema($pdo);
        [$atomicKey, $naiveKey] = self::keys(2, 'concurrency');
        $total = self::PROCESSES * self::ATTEMPTS;
        $atomic = $this->race($label, $dsn, 'atomic', $atomicKey, $pdo);
        $this->assertTrue(self::holds($atomic, $total), "{$label}: concorrência: " . self::PROCESSES . " processos nunca passam do limite: " . json_encode($atomic));
        $this->assertTrue($atomic['busy'] >= 2, "{$label}: concorrência: os processos de fato disputaram (" . $atomic['busy'] . ' com incrementos concedidos)');
        $naive = $this->race($label, $dsn, 'naive', $naiveKey, $pdo);
        $this->assertFalse(self::holds($naive, $total), "{$label}: controle negativo: o armazenamento que lê e depois grava reprova a prova: " . json_encode($naive));
        fwrite(STDOUT, sprintf(
            "    [069] %s, %d processos × %d tentativas num contador de limite %d: atômico %d concedidos, %d batidas gravadas, maior resposta %d; ler-e-gravar (controle) %d concedidos, %d gravadas\n",
            $label,
            self::PROCESSES,
            self::ATTEMPTS,
            self::LIMIT,
            $atomic['granted'],
            $atomic['hits'],
            $atomic['max'],
            $naive['granted'],
            $naive['hits']
        ));
        $this->totals['concurrency'][$label] = $atomic['granted'];
    }

    /**
     * @param array{string, string, string} $dsn
     * @return array{granted: int, denied: int, max: int, hits: int, busy: int}
     */
    private function race(string $label, array $dsn, string $mode, string $key, PDO $pdo): array
    {
        $dir = sys_get_temp_dir() . '/aspec069-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $start = sprintf('%.6F', microtime(true) + 1.0);
        $processes = [];
        $results = [];
        try {
            for ($p = 0; $p < self::PROCESSES; $p++) {
                $command = [
                    '/bin/sh', '-c', 'exec "$0" "$@" </dev/null >/dev/null 2>&1',
                    PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/Support/rate_limit_worker.php',
                    $dsn[0], $dsn[1], $dsn[2], $mode, $key, (string) self::T0, '3600', (string) self::LIMIT, (string) self::ATTEMPTS, $start, "{$dir}/{$p}.json",
                ];
                $process = proc_open($command, [], $pipes, dirname(__DIR__, 2), ['XDEBUG_MODE' => 'off', 'PATH' => (string) getenv('PATH')]);
                $this->assertTrue(is_resource($process), "{$label}: processo {$p} ({$mode}) iniciado");
                $processes[$p] = $process;
            }
            $deadline = microtime(true) + 120;
            foreach ($processes as $process) {
                while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                    usleep(20000);
                }
            }
            foreach (array_keys($processes) as $p) {
                $results[$p] = json_decode((string) @file_get_contents("{$dir}/{$p}.json"), true);
                $this->assertTrue(is_array($results[$p]) && $results[$p]['error'] === null, "{$label}: processo {$p} ({$mode}) terminou sem erro: " . json_encode($results[$p]));
            }
        } finally {
            foreach ($processes as $process) {
                if (proc_get_status($process)['running']) {
                    proc_terminate($process, 9);
                }
                proc_close($process);
            }
            array_map('unlink', glob("{$dir}/*") ?: []);
            @rmdir($dir);
        }
        $hits = $pdo->prepare('SELECT hits FROM rate_limit_counter WHERE counter_key = ? AND window_start = ?');
        $hits->execute([$key, self::T0]);

        return [
            'granted' => array_sum(array_column($results, 'granted')),
            'denied' => array_sum(array_column($results, 'denied')),
            'max' => max(array_column($results, 'max')),
            'hits' => (int) $hits->fetchColumn(),
            'busy' => count(array_filter($results, static fn(array $r): bool => $r['granted'] > 0)),
        ];
    }

    /**
     * The property of the proof: exactly the limit granted (more attempts than the limit were made), exactly the
     * increments granted written, no answer above the limit, every attempt answered.
     *
     * @param array{granted: int, denied: int, max: int, hits: int, busy: int} $race
     */
    private static function holds(array $race, int $attempts): bool
    {
        return $race['granted'] === min($attempts, self::LIMIT) && $race['hits'] === $race['granted'] && $race['max'] <= self::LIMIT && $race['granted'] + $race['denied'] === $attempts;
    }

    // =====================================================================
    // D9: examples 28 to 28.4
    // =====================================================================

    private const EXAMPLES = ['28' => 8, '28.1' => 0, '28.2' => 5, '28.3' => 1, '28.4' => 1];

    private function testExamplesAreTheSameInBothLanguages(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (array_keys(self::EXAMPLES) as $number) {
            $english = ReadmeBlocks::of("{$root}/docs/en/" . self::PAGE, (string) $number);
            $portuguese = ReadmeBlocks::of("{$root}/docs/pt-BR/" . self::PAGE, (string) $number);
            $this->assertCount(1, $english, "um bloco PHP no exemplo {$number} (EN)");
            $this->assertCount(1, $portuguese, "um bloco PHP no exemplo {$number} (pt-BR)");
            $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), "exemplo {$number}: bloco igual fora os comentários");
        }
        foreach (['en', 'pt-BR'] as $language) {
            $text = (string) file_get_contents("{$root}/docs/{$language}/" . self::PAGE);
            foreach (['docs/addenda', 'docs/contratos', '_reversa', '.reversa'] as $internal) {
                $this->assertFalse(str_contains($text, $internal), self::PAGE . " ({$language}): nada interno ({$internal})");
            }
            $nav = (string) file_get_contents("{$root}/docs/{$language}/docs-nav.json");
            $this->assertTrue(str_contains($nav, '"path": "rate-limiting/index"'), "D9: a página está na navegação ({$language})");
            foreach (['index.md', 'concepts/core-features.md', 'project/directory-structure.md'] as $index) {
                $this->assertTrue(str_contains((string) file_get_contents("{$root}/docs/{$language}/{$index}"), 'Module 54') || str_contains((string) file_get_contents("{$root}/docs/{$language}/{$index}"), 'Módulo 54') || str_contains((string) file_get_contents("{$root}/docs/{$language}/{$index}"), 'rate-limiting/index.md'), "D9: {$language}/{$index} fala da página");
            }
        }
        foreach (['README.md' => 'docs/en/', 'README.pt-BR.md' => 'docs/pt-BR/'] as $readme => $folder) {
            $this->assertTrue(str_contains((string) file_get_contents("{$root}/{$readme}"), $folder . self::PAGE), "D9: {$readme} indexa a página");
        }
    }

    private function testExamples(): void
    {
        // The context of example 28: the table, a secret, the clock of the machine (away from the turn of a minute)
        $pdo = self::sqlite();
        self::resetSchema($pdo);
        $secret = random_bytes(32);
        while (time() % 60 >= 57) {
            usleep(200_000);
        }

        // DOC 28 >>>
        $reporter = new class implements IRateLimitErrorReporter {
            public function report(string $policy, \Throwable $error): void
            {
                error_log("rate limit {$policy}: " . $error->getMessage());
            }
        };
        $limiter = new RateLimiter(new PdoRateLimitStore($pdo), new HmacRateLimitKeyHasher($secret), $reporter);

        $verify = new RateLimitPolicy('certificate.verify', [
            new RateLimitRule('per_minute', 3, 60, 'ip'),
            new RateLimitRule('per_hour', 20, 3600, 'ip'),
        ], RateLimitStoreFailure::Allow);

        $visitor = new RateLimitContext(['ip' => '203.0.113.7']);
        $first = $limiter->check($verify, $visitor);
        $limiter->check($verify, $visitor);
        $limiter->check($verify, $visitor);
        $fourth = $limiter->check($verify, $visitor);

        $allowed = [$first->allowed, $first->rule, $first->remaining];
        $refused = [$fourth->allowed, $fourth->rule, $fourth->current, $fourth->retryAfterSeconds];
        $other = $limiter->check($verify, new RateLimitContext(['ip' => '198.51.100.20']))->allowed;
        // <<< DOC 28
        $this->assertTranscribed('28', 'DOC 28');
        $this->assertEquals([true, 'per_minute', 2], $allowed, 'exemplo 28: a primeira passa');
        $this->assertTrue($refused[0] === false && $refused[1] === 'per_minute' && $refused[2] === 3 && $refused[3] >= 1 && $refused[3] <= 60, 'exemplo 28: a quarta é recusada, com a espera até a virada do minuto: ' . json_encode($refused));
        $this->assertTrue($other, 'exemplo 28: outro endereço passa');
        $this->assertEquals(8, (int) $pdo->query('SELECT SUM(hits) FROM rate_limit_counter')->fetchColumn(), 'exemplo 28: 3 + 3 de um endereço, 1 + 1 do outro: a recusa não contou');

        // The context of examples 28.1 to 28.4: a new table, the same secret and reporter
        $pdo = self::sqlite();
        self::resetSchema($pdo);

        // DOC 28.1 >>>
        $now = strtotime('2026-12-01 09:00:00 UTC');
        $limiter = new RateLimiter(
            new PdoRateLimitStore($pdo),
            new HmacRateLimitKeyHasher($secret, ['login' => fn(string $login): string => mb_strtolower(trim($login))]),
            $reporter,
            function () use (&$now): int {
                return $now;
            }
        );
        $login = new RateLimitPolicy('auth.login', [
            new RateLimitRule('five_in_5_minutes', 5, 300, 'login'),
            new RateLimitRule('ten_in_an_hour', 10, 3600, 'login'),
            new RateLimitRule('twenty_in_a_day', 20, 86400, 'login'),
        ], RateLimitStoreFailure::Deny);

        $attempt = function (string $user, bool $rightPassword) use ($limiter, $login): string {
            $context = new RateLimitContext(['login' => $user]);
            $status = $limiter->status($login, $context);
            if (!$status->allowed) {
                return 'wait ' . $status->retryAfterSeconds . ' s';
            }
            if ($rightPassword) {
                return 'welcome';
            }
            $limiter->consume($login, $context);

            return 'wrong password';
        };

        $log = [];
        for ($i = 0; $i < 6; $i++) {
            $log[] = $attempt('Alice', false);
        }
        $now += 200;
        $log[] = $attempt('alice ', true);
        $now += 100;
        for ($i = 0; $i < 6; $i++) {
            $log[] = $attempt('alice', false);
        }
        // <<< DOC 28.1
        $this->assertTranscribed('28.1', 'DOC 28.1');
        $this->assertEquals([...array_fill(0, 5, 'wrong password'), 'wait 300 s', 'wait 100 s', ...array_fill(0, 5, 'wrong password'), 'wait 3300 s'], $log, 'exemplo 28.1: a espera cresce');

        // DOC 28.2 >>>
        $catalog = new InMemoryRuleCatalog([
            new RuleDefinition('VERIFY_PER_MINUTE', 'Certificate checks per minute', 'rate_limit.verify_per_minute', intValue: 3, scope: 'public_site', parameters: ['window_seconds' => 60]),
            new RuleDefinition('VERIFY_PER_HOUR', 'Certificate checks per hour', 'rate_limit.verify_per_hour', intValue: 20, scope: 'public_site', parameters: ['window_seconds' => 3600], active: false),
        ]);
        $policies = new CatalogRateLimitPolicyProvider($catalog);

        $verify = $policies->policy('certificate.verify', 'public_site', [
            new CatalogRateLimitRule('per_minute', 'rate_limit.verify_per_minute', 'ip'),
            new CatalogRateLimitRule('per_hour', 'rate_limit.verify_per_hour', 'ip'),
        ], RateLimitStoreFailure::Allow);
        $numbers = [$verify->rules[0]->limit, $verify->rules[0]->windowSeconds, $verify->inactiveRules];
        $decision = $limiter->check($verify, new RateLimitContext(['ip' => '203.0.113.8']));

        try {
            $policies->policy('certificate.download', 'public_site', [
                new CatalogRateLimitRule('per_minute', 'rate_limit.download_per_minute', 'ip'),
            ], RateLimitStoreFailure::Deny);
            $missing = null;
        } catch (RateLimitPolicyMissingException $e) {
            $missing = $e->getRuleType();
        }
        // <<< DOC 28.2
        $this->assertTranscribed('28.2', 'DOC 28.2');
        $this->assertEquals([[3, 60, ['per_hour']], [true, 'per_minute', 2, ['per_hour']], 'rate_limit.download_per_minute'], [$numbers, [$decision->allowed, $decision->rule, $decision->remaining, $decision->inactiveRules], $missing], 'exemplo 28.2');

        // DOC 28.3 >>>
        // A guard of the host, run before the page of a public route (illustrative: it belongs to the application)
        $guard = function (array $server, callable $page) use ($limiter, $verify): array {
            $decision = $limiter->check($verify, new RateLimitContext(['ip' => $server['REMOTE_ADDR']]));
            if (!$decision->allowed) {
                $headers = $decision->retryAfterSeconds === null ? [] : ['Retry-After' => (string) $decision->retryAfterSeconds];

                return [429, $headers, 'Too many requests'];
            }

            return $page();
        };
        $page = fn(): array => [200, [], 'Certificate 2026-0042 is valid'];

        $statuses = [];
        for ($i = 0; $i < 4; $i++) {
            $statuses[] = $guard(['REMOTE_ADDR' => '192.0.2.10'], $page)[0];
        }
        $tooMany = $guard(['REMOTE_ADDR' => '192.0.2.10'], $page);

        // The same policy around the operation itself, whoever calls it (a screen, an API, a job)
        try {
            $limiter->checkOrThrow($verify, new RateLimitContext(['ip' => '192.0.2.10']));
            $refusal = null;
        } catch (RateLimitExceededException $e) {
            $refusal = $e->getMessage();
        }
        // <<< DOC 28.3
        $this->assertTranscribed('28.3', 'DOC 28.3');
        $this->assertEquals([[200, 200, 200, 429], [429, ['Retry-After' => '60'], 'Too many requests']], [$statuses, $tooMany], 'exemplo 28.3: o adaptador HTTP');
        $this->assertEquals('Rate limit exceeded: policy "certificate.verify", rule "per_minute" (3 per 60 s, 3 counted); retry after 60 s.', $refusal, 'exemplo 28.3: a recusa da operação, sem o endereço');

        // DOC 28.4 >>>
        $purge = function (IRateLimitStoreRetention $store, DateTimeImmutable $before): int {
            $total = 0;
            do {
                $purged = $store->purgeBefore($before, 1000);
                $total += $purged;
            } while ($purged === 1000);

            return $total;
        };

        // In a job that runs every few minutes, $before is new DateTimeImmutable()
        $purged = $purge(new PdoRateLimitStore($pdo), new DateTimeImmutable('@' . ($now + 3600)));
        $left = count((new PdoRateLimitStore($pdo))->counters());
        // <<< DOC 28.4
        $this->assertTranscribed('28.4', 'DOC 28.4');
        $this->assertEquals([5, 1], [$purged, $left], 'exemplo 28.4: os contadores acabados saem, o do dia fica');
    }

    /**
     * The code between the markers is the block of the example, token by token (its `use` lines are imports of this file).
     */
    private function assertTranscribed(string $number, string $name): void
    {
        $source = (string) file_get_contents(__FILE__);
        $start = strpos($source, "// {$name} >>>\n");
        $end = strpos($source, "// <<< {$name}\n");
        $this->assertTrue($start !== false && $end !== false && $end > $start, "transcrição {$name} marcada");
        $transcribed = ReadmeBlocks::codeTokens(substr($source, (int) $start, (int) $end - (int) $start));
        $block = ReadmeBlocks::of(dirname(__DIR__, 2) . '/docs/en/' . self::PAGE, $number)[0] ?? '';
        preg_match_all('/^use ([^;]+);$/m', $block, $uses);
        $this->assertCount(self::EXAMPLES[$number], $uses[1], "{$name}: imports");
        foreach ($uses[1] as $import) {
            $this->assertTrue(str_contains($source, "\nuse {$import};\n"), "{$name}: {$import} é importado por este arquivo também");
        }
        $code = ReadmeBlocks::codeTokens((string) preg_replace('/^use [^;]+;$/m', '', $block));
        $this->assertTrue(count($code) > 30 && $transcribed === $code, sprintf('%s: a transcrição é o código da página (%d tokens transcritos, %d na página)', $name, count($transcribed), count($code)));
    }

    // =====================================================================
    // The coverage guard
    // =====================================================================

    private function testCoverageGuard(bool $withPdo): void
    {
        $root = dirname(__DIR__, 2);
        $folder = $root . '/src';
        $source = (string) file_get_contents(__FILE__);
        $touched = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (str_contains($code, '@version    2.19.0') && str_contains($code, 'forward 069')) {
                $touched[] = substr($file->getPathname(), strlen($folder) + 1, -4);
            }
        }
        sort($touched);
        $declared = self::NEW_FILES;
        sort($declared);
        $this->assertEquals($declared, $touched, 'guarda: todo arquivo de src/ em @version 2.19.0 do forward 069 está declarado aqui');
        $infection = (string) file_get_contents($root . '/infection.json5');
        preg_match_all('/^\s*"(~[^\n]*~)",?$/m', $infection, $excludes);
        $patterns = array_map(static fn(string $quoted): string => (string) json_decode('"' . $quoted . '"'), $excludes[1]);
        $this->assertTrue($patterns !== [], 'guarda: os excludes do infection.json5');
        foreach ($declared as $file) {
            $class = 'Antevemus\\ASpecification\\' . str_replace('/', '\\', $file);
            $code = (string) file_get_contents("{$folder}/{$file}.php");
            $this->assertTrue(str_contains($source, "\nuse {$class};\n"), "{$class} é importado por este módulo");
            $loaded = class_exists($class, false) || interface_exists($class, false) || enum_exists($class, false);
            $this->assertTrue($loaded || (!$withPdo && str_contains($file, 'Pdo')), "{$class} foi carregado por este módulo");
            $this->assertTrue(str_contains($code, 'declare(strict_types=1);') && str_contains($code, '2.19.0, forward 069, D'), "{$file}: strict types, e o docblock diz o que a 2.19.0 trouxe");
            foreach ($patterns as $pattern) {
                $this->assertTrue(preg_match($pattern, $file . '.php') === 0, "{$file}: no escopo de mutação (fora de {$pattern})");
            }
        }
        $this->assertTrue(is_file(self::DDL) && str_contains((string) file_get_contents(self::DDL), 'Since 2.19.0 (forward 069, D4)'), 'guarda: a DDL de referência');
    }

    // =====================================================================
    // Support
    // =====================================================================

    private function limiter(IRateLimitStore $store, ?IRateLimitKeyHasher $hasher = null): RateLimiter
    {
        return new RateLimiter($store, $hasher ?? new HmacRateLimitKeyHasher(self::SECRET), new InMemoryRateLimitErrorReporter(), fn(): int => $this->now);
    }

    /**
     * A store that records every call and holds nothing.
     *
     * @param list<string> $calls
     */
    private function spyStore(array &$calls): IRateLimitStore
    {
        return new class ($calls) implements IRateLimitStore {
            /** @param list<string> $calls */
            public function __construct(private array &$calls)
            {
            }

            public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int
            {
                $this->calls[] = 'tryIncrement';

                return 1;
            }

            public function increment(string $key, int $windowStart, int $windowSeconds): int
            {
                $this->calls[] = 'increment';

                return 1;
            }

            public function count(string $key, int $windowStart): int
            {
                $this->calls[] = 'count';

                return 0;
            }

            public function reset(string $key): void
            {
                $this->calls[] = 'reset';
            }
        };
    }

    /**
     * A store whose methods fail: every one ('all'), or tryIncrement() only.
     *
     * @param list<string>|null $calls
     */
    private function failingStore(?array &$calls, string $which): IRateLimitStore
    {
        $calls = [];

        return new class ($which) implements IRateLimitStore {
            public function __construct(private readonly string $which)
            {
            }

            public function tryIncrement(string $key, int $windowStart, int $windowSeconds, int $limit): ?int
            {
                throw new RateLimitStoreException('Rate limit statement failed: try increment on rate_limit_counter (SQLSTATE 08006, driver code 7). The driver message is not repeated.', '08006', '7');
            }

            public function increment(string $key, int $windowStart, int $windowSeconds): int
            {
                return $this->fail('increment');
            }

            public function count(string $key, int $windowStart): int
            {
                return $this->fail('count');
            }

            public function reset(string $key): void
            {
                throw new RateLimitStoreException('Rate limit statement failed: reset on rate_limit_counter (SQLSTATE 08006, driver code 7). The driver message is not repeated.', '08006', '7');
            }

            private function fail(string $operation): int
            {
                if ($this->which === 'all') {
                    throw new RateLimitStoreException("Rate limit statement failed: {$operation} on rate_limit_counter (SQLSTATE 08006, driver code 7). The driver message is not repeated.", '08006', '7');
                }

                return 0;
            }
        };
    }

    /**
     * The decision as [allowed, rule, limit, window, current, remaining, retry] (and the rules switched off and the
     * failure of the store, with $full).
     *
     * @return list<mixed>
     */
    private static function tuple(RateLimitDecision $d, bool $full = false): array
    {
        $tuple = [$d->allowed, $d->rule, $d->limit, $d->windowSeconds, $d->current, $d->remaining, $d->retryAfterSeconds];

        return $full ? [...$tuple, $d->inactiveRules, $d->storeFailed] : $tuple;
    }

    /**
     * Keys of 64 lower-case hexadecimal characters, in byte order.
     *
     * @return list<string>
     */
    private static function keys(int $count, string $salt = 'battery'): array
    {
        $keys = [];
        for ($i = 1; $i <= $count; $i++) {
            $keys[] = hash('sha256', "module54-{$salt}-{$i}");
        }
        sort($keys, SORT_STRING);

        return $keys;
    }

    /**
     * @param list<array{string, int, int, int}> $rows [key, start, hits, end]
     * @return list<array{key: string, window_start: int, hits: int, expires_at: int}>
     */
    private static function rows(array $rows): array
    {
        $out = array_map(static fn(array $r): array => ['key' => $r[0], 'window_start' => $r[1], 'hits' => $r[2], 'expires_at' => $r[3]], $rows);
        usort($out, static fn(array $a, array $b): int => strcmp($a['key'], $b['key']) ?: $a['window_start'] <=> $b['window_start']);

        return $out;
    }

    /**
     * @param list<array{key: string, window_start: int, hits: int, expires_at: int}> $rows
     * @return array{key: string, window_start: int, hits: int, expires_at: int}|null
     */
    private static function find(array $rows, string $key, int $start): ?array
    {
        foreach ($rows as $row) {
            if ($row['key'] === $key && $row['window_start'] === $start) {
                return $row;
            }
        }

        return null;
    }

    /** An instant from Unix seconds, with the fraction. */
    private static function at(int|float $seconds): DateTimeImmutable
    {
        return (DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $seconds)) ?: throw new RuntimeException('instant'));
    }

    private static function dump(mixed $value): string
    {
        ob_start();
        var_dump($value);

        return (string) ob_get_clean();
    }

    private function messageOf(Closure $call): string
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e->getMessage();
        }

        return '';
    }

    private static function statements(string $ddl): string
    {
        return implode("\n", array_filter(explode("\n", $ddl), static fn(string $line): bool => !str_starts_with(ltrim($line), '--')));
    }

    private static function resetSchema(PDO $pdo): void
    {
        $pdo->exec('DROP TABLE IF EXISTS rate_limit_counter');
        foreach (explode(';', self::statements((string) file_get_contents(self::DDL))) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    }

    private static function dropSchema(PDO $pdo): void
    {
        foreach (['m54_note', 'm54_counter', 'rate_limit_counter'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private static function sqlite(): PDO
    {
        return new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /**
     * A SQLite connection in memory that records every statement (`statements`), runs `onPrepare` before a statement is
     * prepared, answers false to the exec() of a statement starting with `failExec` and reports `fakeError` from
     * errorInfo().
     */
    private static function recordingSqlite(): PDO
    {
        return new class ('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
            /** @var list<string> */
            public array $statements = [];

            /** @var (Closure(string): void)|null */
            public ?Closure $onPrepare = null;

            public ?string $failExec = null;

            /** @var array<int, mixed>|null */
            public ?array $fakeError = null;

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                $this->statements[] = $query;
                if ($this->onPrepare !== null) {
                    ($this->onPrepare)($query);
                }

                return parent::prepare($query, $options);
            }

            public function exec(string $statement): int|false
            {
                $this->statements[] = $statement;
                if ($this->failExec !== null && str_starts_with($statement, $this->failExec)) {
                    return false;
                }

                return parent::exec($statement);
            }

            /** @return array<int, mixed> */
            public function errorInfo(): array
            {
                return $this->fakeError ?? parent::errorInfo();
            }
        };
    }

    /** @return array{string, string, string} */
    private static function environmentDsn(string $family): array
    {
        $prefix = 'ASPEC_PDO_' . strtoupper($family);

        return [(string) getenv($prefix . '_DSN'), (string) getenv($prefix . '_USER'), (string) getenv($prefix . '_PASSWORD')];
    }

    private static function connectFromEnvironment(string $family): ?PDO
    {
        [$dsn, $user, $password] = self::environmentDsn($family);
        if ($dsn === '') {
            return null;
        }

        return new PDO($dsn, $user === '' ? null : $user, $password === '' ? null : $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private static function hookedFromEnvironment(string $family): Module50HookPdo
    {
        [$dsn, $user, $password] = self::environmentDsn($family);

        return new Module50HookPdo($dsn, $user === '' ? null : $user, $password === '' ? null : $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
