<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Unit;

use Antevemus\ASpecification\Cache\CachedDocumentMatrixCatalog;
use Antevemus\ASpecification\Cache\CachedRuleCatalog;
use Antevemus\ASpecification\Cache\CachedRuleStateCatalog;
use Antevemus\ASpecification\Cache\CachedRuleStateDocumentMatrixCatalog;
use Antevemus\ASpecification\Cache\CachedRuleTypeCatalog;
use Antevemus\ASpecification\Cache\CachedRuleTypeDocumentMatrixCatalog;
use Antevemus\ASpecification\Cache\ICatalogVersion;
use Antevemus\ASpecification\Contracts\Engine\IDescribedDocumentRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IDocumentMatrixStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IDocumentRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleTypeCatalog;
use Antevemus\ASpecification\Engine\DocumentMatrixState;
use Antevemus\ASpecification\Engine\DocumentRequirementKey;
use Antevemus\ASpecification\Engine\DocumentRequirementMode;
use Antevemus\ASpecification\Engine\DocumentRuleDefinition;
use Antevemus\ASpecification\Engine\Exceptions\RuleEngineException;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\PdoRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\Engine\RulePrecedence;
use Antevemus\ASpecification\Engine\RuleState;
use Antevemus\ASpecification\Engine\RuleStateKind;
use Antevemus\ASpecification\FeatureFlags\InMemoryFeatureFlagErrorReporter;
use Antevemus\ASpecification\Tests\Support\ArrayCache;
use Antevemus\ASpecification\Tests\Support\Module53DelegatingCatalog;
use Antevemus\ASpecification\Tests\Support\PdoRecordingPdo;
use Antevemus\ASpecification\Tests\Support\ReadmeBlocks;
use Antevemus\ASpecification\Tests\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * Module53_DocumentMatrixStateTest - Forward 068 (2.18.0): the state of the document requirement matrix (required,
 * switched off or not configured) and the cache that keeps every capability of the catalog.
 *
 * - D2: DocumentMatrixState (the value: its order, its repeats, the kind it refuses); InMemoryRuleCatalog::addDocumentGroup()
 *   (a group switched off, a group without requirements, the refusals) and findDocumentMatrixState(); the decision case by
 *   case, in memory and over PDO; the capability apart (IRuleCatalog and the published interfaces gain no method,
 *   findDocumentRules() no parameter);
 * - D2 over PDO: one query (its SQL pinned), a group without requirements (LEFT JOIN), a key held by two rows listed once, a
 *   scope of another case, the description of the group; the SQL of findDocumentRules() byte for byte the one of 2.17.0
 *   (eighteen statements recorded from the PdoRuleCatalog of 2.17.0, main 58411e7: the reference names, a schema, the
 *   description mapped, the Portuguese names of 1.6.x with and without the description, names of one's own; null, '' and
 *   a scenario);
 * - D3: CachedRuleCatalog::decorate() over the six combinations of capabilities (none, type, state, and each one with the
 *   state of the matrix) answers a decorator with exactly the capabilities of the catalog; every catalog class of src/
 *   (found by reading the declarations) has a combination covered; the state of the matrix through the cache (one read
 *   per key, keys of its own, the entries of findDocumentRules() unchanged, a damaged entry a miss, reported, a cache that
 *   fails, invalidate(), the version, withAsOf()); RulePrecedence::findRuleState() (forward 068, D1) through every
 *   decorator with the state;
 * - D4: the property: matrices generated from the seeds SEEDS (groups on and off, with and without scenario, of several
 *   scopes, with and without requirements, requirements on and off, with and without description), every query of a grid
 *   answered by every catalog of the pool (memory, the three decorators of the matrix over memory, PDO over SQLite with and
 *   without the description, withAsOf(), the cache over PDO; twice: miss and hit) equal to an oracle written apart from the
 *   library, `rules` equal to findDocumentRules() always; the coverage guard of the pool (every concrete class of src/
 *   implementing IDocumentMatrixStateCatalog, found by reading the source, is in the pool and answered it); with
 *   ASPEC_PDO_{PGSQL,MYSQL,MARIADB}_DSN, the property and the PDO cases over PostgreSQL, MySQL and MariaDB;
 * - D5: example 22.5 run as written, the same code in both languages;
 * - the coverage guard of the files: every file of src/ at `@version 2.18.0` that names forward 068 is declared here,
 *   imported, loaded, and in the mutation scope.
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Unit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class Module53_DocumentMatrixStateTest extends TestCase
{
    /** Files of src/ born in 2.18.0 by forward 068. */
    public const NEW_FILES = [
        'Cache/CachedDocumentMatrixCatalog',
        'Cache/CachedRuleStateDocumentMatrixCatalog',
        'Cache/CachedRuleTypeDocumentMatrixCatalog',
        'Contracts/Engine/IDocumentMatrixStateCatalog',
        'Engine/DocumentMatrixState',
    ];

    /** Files of src/ changed in 2.18.0 by forward 068: `@version 2.18.0`, and their docblock says what changed. */
    public const CHANGED_FILES = [
        'Cache/CachedRuleCatalog',
        'Cache/CachedRuleStateCatalog',
        'Engine/InMemoryRuleCatalog',
        'Engine/PdoRuleCatalog',
        'Engine/RulePrecedence',
        'Engine/RuleState',
        'Engine/RuleStateKind',
    ];

    /** The concrete classes of the library that implement IDocumentMatrixStateCatalog: each one is in the pool of the property. */
    private const POOL = [
        InMemoryRuleCatalog::class,
        PdoRuleCatalog::class,
        CachedDocumentMatrixCatalog::class,
        CachedRuleTypeDocumentMatrixCatalog::class,
        CachedRuleStateDocumentMatrixCatalog::class,
    ];

    /** Seeds of the property (D4): fixed. */
    private const SEEDS = [20261201, 20261202, 20261203];

    private const GROUPS_PER_SEED = 30;

    private const DDL = __DIR__ . '/../../resources/sql/rule_catalog.ansi.sql';

    private const PAGE = 'rule-engine/real-consumer.md';

    /** sha1 of the eighteen statements of findDocumentRules() recorded from 2.17.0 (testSqlOfFindDocumentRulesIsThatOf2_17()). */
    private const SQL_2_17_SHA1 = 'eb66fcf7fbc341cc7458e67e8a0a86e2cee139a0';

    private int $now = 9_000_000;

    /** @var array<class-string, true> Classes of the pool that answered a query of the property */
    private array $exercised = [];

    /** @var array<string, array<string, int>> store => kind of the oracle (and what made it) => count, over every seed */
    public array $totals = [];

    public function run(): void
    {
        $this->testValue();
        $this->testInMemory();
        $this->testDecisionCaseByCase(null, 'memória');
        $this->testTheCapabilityApart();
        $this->testExampleIsTheSameInBothLanguages();
        $withCache = interface_exists(CacheInterface::class);
        if ($withCache) {
            $this->testDecorateKeepsEveryCapability();
            $this->testTheStateThroughTheCache();
        }
        foreach (self::SEEDS as $seed) {
            $this->property($seed, null, 'memória');
        }
        fwrite(STDOUT, '    [068] propriedade em memória (sementes ' . implode(', ', self::SEEDS) . '): ' . json_encode($this->totals['memória'], JSON_UNESCAPED_UNICODE) . "\n");
        foreach (['active', 'active com desligadas', 'inactive: grupo', 'inactive: exigência', 'missing: sem grupo', 'missing: só grupos vazios'] as $case) {
            $this->assertTrue(($this->totals['memória'][$case] ?? 0) > 0, "D4: o gerador alcança o caso «{$case}»");
        }

        if (!extension_loaded('pdo_sqlite')) {
            fwrite(STDOUT, "    [AVISO] pdo_sqlite ausente; o Módulo 53 roda só a parte em memória.\n");
            $this->testCoverageGuard(false);

            return;
        }
        $this->testSqlOfFindDocumentRulesIsThatOf2_17();
        $this->testSqlOfTheMatrixRead();
        $this->testDecisionCaseByCase(self::sqlite(), 'SQLite');
        $this->testPdoSpecifics(self::sqlite(), 'SQLite');
        foreach (self::SEEDS as $seed) {
            $this->property($seed, self::sqlite(), 'SQLite');
        }
        $this->testExample225();

        foreach (['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $family => $label) {
            $pdo = self::connectFromEnvironment($family);
            if ($pdo === null) {
                fwrite(STDOUT, '    [AVISO] ASPEC_PDO_' . strtoupper($family) . "_DSN não definido; Módulo 53 em {$label} pulado.\n");
                continue;
            }
            $before = $this->getAssertionCount();
            self::resetSchema($pdo);
            $this->testDecisionCaseByCase($pdo, $label);
            self::resetSchema($pdo);
            $this->testPdoSpecifics($pdo, $label);
            self::resetSchema($pdo);
            $this->property(self::SEEDS[0], $pdo, $label);
            self::dropSchema($pdo);
            fwrite(STDOUT, "    [068] {$label} " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ': estado da matriz, casos e propriedade OK (' . ($this->getAssertionCount() - $before) . " asserções)\n");
        }

        $this->testCoverageGuard(true);
    }

    // =====================================================================
    // D2: the value
    // =====================================================================

    private function testValue(): void
    {
        $doc = new DocumentRuleDefinition('g', 'id_card', 's');
        $k = static fn(string $group, string $type, ?string $set = null): DocumentRequirementKey => new DocumentRequirementKey($group, $type, $set);
        $texts = static fn(DocumentMatrixState $state): array => array_map(static fn(DocumentRequirementKey $key): string => $key->toString(), $state->inactiveRequirements);

        $active = new DocumentMatrixState(RuleStateKind::Active, ['a' => $doc], ['b', 'a', 'b', '10', '9'], [$k('g2', 'A'), $k('g1', 'B', 'x'), $k('g1', 'B'), $k('g1', 'A', 'z'), $k('g1', 'B'), $k('g1', 'B', '')]);
        $this->assertTrue($active->rules === [$doc] && $active->isActive() && !$active->isInactive() && !$active->isMissing(), 'D2: ativa, as exigências em lista');
        $this->assertEquals(['10', '9', 'a', 'b'], $active->inactiveGroups, 'D2: os grupos em ordem de bytes, sem repetição (códigos numéricos continuam texto)');
        $this->assertEquals(
            ['["g1","A","z"]', '["g1","B",null]', '["g1","B",""]', '["g1","B","x"]', '["g2","A",null]'],
            $texts($active),
            'D2: as chaves por grupo, tipo e conjunto (nenhum antes), sem repetição; null e "" distintos'
        );
        $this->assertTrue($active->inactiveRequirements[1]->alternativeSetCode === null && $active->inactiveRequirements[2]->alternativeSetCode === '', 'D2: null antes de ""');
        // The order does not depend on the order given: every permutation of one group and type with the sets null, '',
        // 'a' and 'b' (null and '' tie in strcmp(), so only the rule "none first" orders them)
        $permutations = static function (array $items) use (&$permutations): array {
            if (count($items) <= 1) {
                return [$items];
            }
            $all = [];
            foreach ($items as $i => $item) {
                $rest = $items;
                unset($rest[$i]);
                foreach ($permutations(array_values($rest)) as $tail) {
                    $all[] = [$item, ...$tail];
                }
            }
            return $all;
        };
        $orders = $permutations([null, '', 'a', 'b']);
        $this->assertEquals(24, count($orders), 'D2: as 24 ordens de entrada');
        foreach ($orders as $order) {
            $state = new DocumentMatrixState(RuleStateKind::Inactive, [], [], array_map(static fn(?string $set): DocumentRequirementKey => $k('g', 'T', $set), $order));
            $this->assertEquals(['["g","T",null]', '["g","T",""]', '["g","T","a"]', '["g","T","b"]'], $texts($state), 'D2: nenhum, "", a, b, qualquer que seja a ordem dada (' . json_encode($order) . ')');
        }

        $byGroup = new DocumentMatrixState(RuleStateKind::Inactive, [], ['g']);
        $this->assertTrue(!$byGroup->isActive() && $byGroup->isInactive() && !$byGroup->isMissing() && $byGroup->rules === [] && $byGroup->inactiveRequirements === [], 'D2: desligada por um grupo');
        $byRequirement = new DocumentMatrixState(RuleStateKind::Inactive, [], [], [$k('g', 'A')]);
        $this->assertTrue($byRequirement->isInactive() && $byRequirement->inactiveGroups === [], 'D2: desligada por uma exigência');
        $missing = new DocumentMatrixState(RuleStateKind::Missing);
        $this->assertTrue(!$missing->isActive() && !$missing->isInactive() && $missing->isMissing() && $missing->rules === [] && $missing->inactiveGroups === [] && $missing->inactiveRequirements === [], 'D2: ausente');

        $refused = [
            'ativa sem exigência' => [fn() => new DocumentMatrixState(RuleStateKind::Active, [], ['g']), 'A document matrix state active must be inactive: no requirement applies and something was switched off.'],
            'ativa vazia' => [fn() => new DocumentMatrixState(RuleStateKind::Active), 'A document matrix state active must be missing: no requirement applies and nothing was switched off.'],
            'desligada com exigência' => [fn() => new DocumentMatrixState(RuleStateKind::Inactive, [$doc], ['g']), 'A document matrix state inactive must be active: a requirement applies.'],
            'desligada sem nada desligado' => [fn() => new DocumentMatrixState(RuleStateKind::Inactive), 'A document matrix state inactive must be missing: no requirement applies and nothing was switched off.'],
            'ausente com grupo desligado' => [fn() => new DocumentMatrixState(RuleStateKind::Missing, [], ['g']), 'A document matrix state missing must be inactive: no requirement applies and something was switched off.'],
            'ausente com exigência desligada' => [fn() => new DocumentMatrixState(RuleStateKind::Missing, [], [], [$k('g', 'A')]), 'A document matrix state missing must be inactive: no requirement applies and something was switched off.'],
            'ausente com exigência' => [fn() => new DocumentMatrixState(RuleStateKind::Missing, [$doc]), 'A document matrix state missing must be active: a requirement applies.'],
            'exigência que não é exigência' => [fn() => new DocumentMatrixState(RuleStateKind::Active, ['id_card']), 'The rules of a document matrix state must be document requirements, string given.'],
            'grupo que não é texto' => [fn() => new DocumentMatrixState(RuleStateKind::Inactive, [], [12]), 'The inactive groups of a document matrix state must be group codes, int given.'],
            'chave que não é chave' => [fn() => new DocumentMatrixState(RuleStateKind::Inactive, [], [], ['["g","A",null]']), 'The inactive requirements of a document matrix state must be DocumentRequirementKey, string given.'],
            'regra de negócio no lugar de exigência' => [fn() => new DocumentMatrixState(RuleStateKind::Active, [new RuleDefinition('r', 'r', 't')]), 'The rules of a document matrix state must be document requirements, ' . RuleDefinition::class . ' given.'],
        ];
        foreach ($refused as $name => [$build, $message]) {
            $e = $this->assertThrows(InvalidArgumentException::class, $build, "D2: {$name}");
            $this->assertEquals($message, $e->getMessage(), "D2: a mensagem ({$name})");
        }
        $class = new \ReflectionClass(DocumentMatrixState::class);
        $this->assertTrue($class->isFinal() && $class->isReadOnly(), 'D2: final e imutável');
        $properties = array_map(static fn(\ReflectionProperty $p): string => $p->getName(), $class->getProperties());
        sort($properties);
        $this->assertEquals(['inactiveGroups', 'inactiveRequirements', 'kind', 'rules'], $properties, 'D2: os quatro campos');
    }

    // =====================================================================
    // D2: in memory
    // =====================================================================

    private function testInMemory(): void
    {
        $doc = static fn(string $group, string $type, bool $active = true, ?string $scenario = null, string $scope = 's', int $sort = 0, ?string $set = null): DocumentRuleDefinition => new DocumentRuleDefinition(
            $group,
            $type,
            $scope,
            $set === null ? DocumentRequirementMode::ALL : DocumentRequirementMode::ONE_OF_SET,
            $set,
            null,
            $sort,
            $active,
            $scenario
        );
        $types = static fn(array $documents): array => array_map(static fn(IDocumentRuleDefinition $d): string => $d->getDocumentTypeCode(), $documents);

        // Without declared groups: findDocumentRules() as before, a requirement switched off listed in its implicit group
        $plain = new InMemoryRuleCatalog([], [$doc('g', 'A', true, null, 's', 2), $doc('g', 'B', false), $doc('h', 'C', true, 'x', 's', 1)]);
        $this->assertEquals(['A'], $types($plain->findDocumentRules('s')), 'D2: sem grupos declarados, findDocumentRules() inalterado');
        $this->assertEquals(['C', 'A'], $types($plain->findDocumentRules('s', 'x')), 'D2: e a ordem de sempre');
        $state = $plain->findDocumentMatrixState('s');
        $this->assertTrue($state->isActive() && $state->rules === $plain->findDocumentRules('s') && $state->inactiveGroups === [], 'D2: ativa, rules = findDocumentRules()');
        $this->assertEquals(['["g","B",null]'], array_map(static fn(DocumentRequirementKey $key): string => $key->toString(), $state->inactiveRequirements), 'D2: a exigência desligada do grupo implícito (ligado)');

        // Declared groups
        $catalog = (new InMemoryRuleCatalog())
            ->addDocumentGroup('on', 's', 'x')
            ->addDocumentGroup('off', 's', null, false)
            ->addDocumentGroup('empty', 's', 'y')
            ->addDocumentGroup('empty_off', 's', 'z', false)
            ->addDocumentGroup('other', 'other', null, false)
            ->addDocumentGroup('blank', 's', '')
            ->addDocumentRule($doc('on', 'A', true, 'x'))
            ->addDocumentRule($doc('on', 'B', false, 'x'))
            ->addDocumentRule($doc('off', 'C'))
            ->addDocumentRule($doc('off', 'D', false))
            ->addDocumentRule($doc('blank', 'E', false, ''));
        $view = static fn(DocumentMatrixState $s): array => [$s->kind->value, array_map(static fn(IDocumentRuleDefinition $d): string => $d->getDocumentTypeCode(), $s->rules), $s->inactiveGroups, array_map(static fn(DocumentRequirementKey $key): string => $key->documentTypeCode, $s->inactiveRequirements)];
        $this->assertEquals([], $catalog->findDocumentRules('s'), 'D2: a exigência ligada de um grupo desligado sai de findDocumentRules()');
        $this->assertEquals(['A'], $types($catalog->findDocumentRules('s', 'x')), 'D2: o grupo ligado');
        $this->assertEquals(['inactive', [], ['off'], ['E']], $view($catalog->findDocumentMatrixState('s')), 'D2: grupo desligado (sem cenário vale para todos), a exigência dele não é listada; cenário "" = sem cenário');
        $this->assertEquals(['inactive', [], ['off'], ['E']], $view($catalog->findDocumentMatrixState('s', '')), 'D2: pedido "" = null');
        $this->assertEquals(['active', ['A'], ['off'], ['E', 'B']], $view($catalog->findDocumentMatrixState('s', 'x')), 'D2: ativa, com o que mais foi desligado (as chaves pelo código do grupo)');
        $this->assertEquals(['inactive', [], ['off'], ['E']], $view($catalog->findDocumentMatrixState('s', 'y')), 'D2: o grupo vazio ligado não conta');
        $this->assertEquals(['inactive', [], ['empty_off', 'off'], ['E']], $view($catalog->findDocumentMatrixState('s', 'z')), 'D2: o grupo vazio desligado conta');
        $this->assertEquals(['inactive', [], ['other'], []], $view($catalog->findDocumentMatrixState('other')), 'D2: outro escopo');
        $this->assertEquals(['missing', [], [], []], $view($catalog->findDocumentMatrixState('none')), 'D2: nenhum grupo');
        $this->assertEquals(['missing', [], [], []], $view((new InMemoryRuleCatalog())->addDocumentGroup('empty', 's')->findDocumentMatrixState('s')), 'D2: só um grupo vazio ligado = falta de configuração');
        $this->assertEquals(['missing', [], [], []], $view((new InMemoryRuleCatalog())->addDocumentGroup('y_only', 's', 'y', false)->findDocumentMatrixState('s', 'x')), 'D2: grupo de outro cenário não conta');
        $this->assertEquals(['missing', [], [], []], $view((new InMemoryRuleCatalog())->addDocumentGroup('y_only', 's', 'y', false)->findDocumentMatrixState('s')), 'D2: grupo de cenário, pedido sem cenário');
        $this->assertEquals(['missing', [], [], []], $view((new InMemoryRuleCatalog())->addDocumentGroup('S', 'S', null, false)->findDocumentMatrixState('s')), 'D2: o escopo casa exato (maiúsculas)');
        $this->assertEquals(['inactive', [], ['12'], []], $view((new InMemoryRuleCatalog())->addDocumentGroup('12', 's', null, false)->findDocumentMatrixState('s')), 'D2: código numérico continua texto');

        // Refusals
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', 's')->addDocumentGroup('g', 's'), 'D2: grupo declarado duas vezes');
        $this->assertEquals('Document requirement group "g" was declared already.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', ' '), 'D2: escopo vazio');
        $this->assertEquals('Document requirement group "g" must declare a non-empty operational scope.', $e->getMessage());
        $this->assertThrows(InvalidArgumentException::class, fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', ''), 'D2: escopo ""');
        $message = 'Document requirement "A" of group "g" must have the scope and the scenario of its group.';
        foreach ([
            'outro escopo depois do grupo' => fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', 's')->addDocumentRule($doc('g', 'A', true, null, 't')),
            'outro cenário depois do grupo' => fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', 's', 'x')->addDocumentRule($doc('g', 'A', true, 'y')),
            'cenário onde o grupo não tem' => fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', 's')->addDocumentRule($doc('g', 'A', true, 'x')),
            'sem cenário onde o grupo tem' => fn() => (new InMemoryRuleCatalog())->addDocumentGroup('g', 's', 'x')->addDocumentRule($doc('g', 'A')),
            'grupo declarado depois, outro escopo' => fn() => (new InMemoryRuleCatalog([], [$doc('h', 'B'), $doc('g', 'A', true, null, 't')]))->addDocumentGroup('g', 's'),
            'grupo declarado depois, outro cenário' => fn() => (new InMemoryRuleCatalog([], [$doc('g', 'A', true, 'x')]))->addDocumentGroup('g', 's', 'y'),
        ] as $name => $build) {
            $e = $this->assertThrows(InvalidArgumentException::class, $build, "D2: {$name}");
            $this->assertEquals($message, $e->getMessage(), "D2: a mensagem ({$name})");
        }
        $refusedLate = new InMemoryRuleCatalog([], [$doc('g', 'A', true, 'x')]);
        $this->assertThrows(InvalidArgumentException::class, fn() => $refusedLate->addDocumentGroup('g', 's', 'y', false));
        $this->assertEquals(['A'], $types($refusedLate->findDocumentRules('s', 'x')), 'D2: o grupo recusado não foi declarado');
        $same = (new InMemoryRuleCatalog([], [$doc('g', 'A', true, '')]))->addDocumentGroup('g', 's', null, false)->addDocumentRule($doc('g', 'B', true, null))->addDocumentGroup('h', 's', '')->addDocumentRule($doc('h', 'C', true, ''));
        $this->assertEquals(['C'], $types($same->findDocumentRules('s')), 'D2: "" e null são o mesmo cenário, nos dois lados');
    }

    // =====================================================================
    // D2: the decision, case by case (memory, then the same cases over PDO)
    // =====================================================================

    private function testDecisionCaseByCase(?PDO $pdo, string $label): void
    {
        $group = static fn(int $id, string $code, ?string $scenario = null, string $active = 'Y', string $scope = 'person', int $sort = 0): array => ['id' => $id, 'code' => $code, 'scope' => $scope, 'scenario' => $scenario, 'sort_order' => $sort, 'active' => $active, 'description' => null];
        $requirement = static fn(int $id, int $groupId, string $type, string $active = 'Y', int $sort = 0, ?string $set = null): array => ['id' => $id, 'group_id' => $groupId, 'document_type_code' => $type, 'requirement_mode' => $set === null ? 'all' : 'one_of_set', 'alternative_set_code' => $set, 'condition_expression' => null, 'sort_order' => $sort, 'active' => $active];
        // name => [groups, requirements, scenario, [kind, rule types, inactive groups, inactive requirement types]]
        $cases = [
            'nenhum grupo' => [[], [], 'pf', ['missing', [], [], []]],
            'só um grupo vazio ligado' => [[$group(1, 'g1', 'pf')], [], 'pf', ['missing', [], [], []]],
            'um grupo vazio desligado' => [[$group(1, 'g1', 'pf', 'N')], [], 'pf', ['inactive', [], ['g1'], []]],
            'grupo ligado, exigência desligada' => [[$group(1, 'g1', 'pf')], [$requirement(1, 1, 'A', 'N')], 'pf', ['inactive', [], [], ['A']]],
            'grupo desligado, exigência ligada: só o grupo' => [[$group(1, 'g1', 'pf', 'N')], [$requirement(1, 1, 'A')], 'pf', ['inactive', [], ['g1'], []]],
            'grupo desligado, exigência desligada: só o grupo' => [[$group(1, 'g1', 'pf', 'N')], [$requirement(1, 1, 'A', 'N')], 'pf', ['inactive', [], ['g1'], []]],
            'ativa, com um grupo desligado ao lado' => [[$group(1, 'g1', 'pf'), $group(2, 'g2', null, 'N')], [$requirement(1, 1, 'A'), $requirement(2, 2, 'B')], 'pf', ['active', ['A'], ['g2'], []]],
            'ativa, com uma exigência desligada no mesmo grupo' => [[$group(1, 'g1', 'pf')], [$requirement(1, 1, 'A', 'Y', 2), $requirement(2, 1, 'B', 'N'), $requirement(3, 1, 'C', 'Y', 1)], 'pf', ['active', ['C', 'A'], [], ['B']]],
            'grupo desligado de outro cenário não conta' => [[$group(1, 'g1', 'pj', 'N')], [$requirement(1, 1, 'A')], 'pf', ['missing', [], [], []]],
            'grupo sem cenário desligado vale para o cenário' => [[$group(1, 'g1', null, 'N')], [], 'pf', ['inactive', [], ['g1'], []]],
            'grupo de cenário, pedido sem cenário' => [[$group(1, 'g1', 'pf', 'N')], [], null, ['missing', [], [], []]],
            'pedido "" = sem cenário' => [[$group(1, 'g1', null, 'N'), $group(2, 'g2', 'pf', 'N')], [], '', ['inactive', [], ['g1'], []]],
            'cenário "" no grupo = sem cenário' => [[$group(1, 'g1', '')], [$requirement(1, 1, 'A')], 'pf', ['active', ['A'], [], []]],
            'outro escopo não conta' => [[$group(1, 'g1', null, 'N', 'company')], [$requirement(1, 1, 'A')], 'pf', ['missing', [], [], []]],
            'grupo ligado vazio e grupo desligado: desligada' => [[$group(1, 'g1', 'pf'), $group(2, 'g2', 'pf', 'N')], [], 'pf', ['inactive', [], ['g2'], []]],
            'todos os grupos da PJ desligados (o caso do consumidor real)' => [[$group(1, 'pj_docs', 'pj', 'N'), $group(2, 'pj_partners', 'pj', 'N')], [$requirement(1, 1, 'articles'), $requirement(2, 2, 'partner_id')], 'pj', ['inactive', [], ['pj_docs', 'pj_partners'], []]],
        ];
        foreach ($cases as $name => [$groups, $requirements, $scenario, $expected]) {
            $catalog = $pdo === null ? self::memoryOf($groups, $requirements) : self::pdoOf($pdo, $groups, $requirements);
            $state = $catalog->findDocumentMatrixState('person', $scenario);
            $got = [
                $state->kind->value,
                array_map(static fn(IDocumentRuleDefinition $d): string => $d->getDocumentTypeCode(), $state->rules),
                $state->inactiveGroups,
                array_map(static fn(DocumentRequirementKey $key): string => $key->documentTypeCode, $state->inactiveRequirements),
            ];
            $this->assertEquals($expected, $got, "D2 {$label}: {$name}");
            $this->assertTrue($state->rules == $catalog->findDocumentRules('person', $scenario), "D2 {$label}: rules = findDocumentRules() ({$name})");
            $oracle = self::oracle($groups, $requirements, 'person', $scenario, false);
            $this->assertEquals($oracle[0], $got[0], "D2 {$label}: o oráculo concorda ({$name})");
        }
    }

    // =====================================================================
    // D2: the capability apart
    // =====================================================================

    private function testTheCapabilityApart(): void
    {
        $this->assertEquals(['findDocumentMatrixState'], array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(IDocumentMatrixStateCatalog::class))->getMethods()), 'D2: um método');
        $this->assertTrue((new \ReflectionClass(IDocumentMatrixStateCatalog::class))->getInterfaceNames() === [], 'D2: não estende nada (nem IRuleCatalog)');
        foreach ([IRuleCatalog::class => 3, IRuleTypeCatalog::class => 1, IRuleStateCatalog::class => 2, IDocumentRuleDefinition::class => 9, IDescribedDocumentRuleDefinition::class => 10, ICatalogVersion::class => 1] as $published => $methods) {
            $this->assertCount($methods, (new \ReflectionClass($published))->getMethods(), "{$published}: nenhum método novo");
        }
        $this->assertEquals(2, (new \ReflectionMethod(IRuleCatalog::class, 'findDocumentRules'))->getNumberOfParameters(), 'D2: findDocumentRules() sem $includeInactive');
        foreach ([InMemoryRuleCatalog::class, PdoRuleCatalog::class] as $class) {
            $this->assertTrue((new \ReflectionClass($class))->implementsInterface(IDocumentMatrixStateCatalog::class), "D2: {$class} implementa a capacidade");
            $this->assertEquals(2, (new \ReflectionMethod($class, 'findDocumentRules'))->getNumberOfParameters(), "D2: {$class}::findDocumentRules() sem parâmetro novo");
        }
        $this->assertEquals(7, (new \ReflectionMethod(CachedRuleCatalog::class, 'decorate'))->getNumberOfParameters(), 'D3: a assinatura de decorate() não muda');

        // D1 (the oracle and the negative control live in Module 51): the generic rule decides, and the catalog that
        // answers the state of a rule answers the state of the matrix too
        $catalog = (new InMemoryRuleCatalog([
            new RuleDefinition('gold', 'gold', 't', scope: 's', parameters: ['product_code' => 'P', 'plan_code' => 'L'], active: false),
        ]))->addDocumentGroup('off', 's', null, false);
        $state = RulePrecedence::findRuleState($catalog, 's', 't', null, ['product_code' => 'P', 'plan_code' => 'L']);
        $this->assertTrue($state instanceof RuleState && $state->isMissing() && $state->inactive[0]->getCode() === 'gold', 'D1: só a específica desligada = Missing, e ela listada');
        $this->assertTrue($catalog->findDocumentMatrixState('s')->isInactive(), 'D2: o mesmo catálogo, a matriz desligada');
    }

    // =====================================================================
    // D3: the cache keeps every capability
    // =====================================================================

    private function testDecorateKeepsEveryCapability(): void
    {
        $memory = (new InMemoryRuleCatalog([new RuleDefinition('g', 'g', 't', scope: 's', active: false)]))->addDocumentGroup('off', 's', null, false);
        $capabilities = static fn(object $catalog): array => array_values(array_filter([IRuleTypeCatalog::class, IRuleStateCatalog::class, IDocumentMatrixStateCatalog::class], static fn(string $i): bool => $catalog instanceof $i));
        // combination => [catalog with exactly those capabilities, the decorator decorate() answers]
        $combinations = [
            'nenhuma' => [new class ($memory) extends Module53DelegatingCatalog {
            }, CachedRuleCatalog::class],
            'tipo' => [new class ($memory) extends Module53DelegatingCatalog implements IRuleTypeCatalog {
            }, CachedRuleTypeCatalog::class],
            'estado' => [new class ($memory) extends Module53DelegatingCatalog implements IRuleStateCatalog {
            }, CachedRuleStateCatalog::class],
            'matriz' => [new class ($memory) extends Module53DelegatingCatalog implements IDocumentMatrixStateCatalog {
            }, CachedDocumentMatrixCatalog::class],
            'tipo + matriz' => [new class ($memory) extends Module53DelegatingCatalog implements IRuleTypeCatalog, IDocumentMatrixStateCatalog {
            }, CachedRuleTypeDocumentMatrixCatalog::class],
            'estado + matriz' => [new class ($memory) extends Module53DelegatingCatalog implements IRuleStateCatalog, IDocumentMatrixStateCatalog {
            }, CachedRuleStateDocumentMatrixCatalog::class],
        ];
        $covered = [];
        foreach ($combinations as $name => [$inner, $decoratorClass]) {
            $decorated = CachedRuleCatalog::decorate($inner, new ArrayCache(fn(): int => $this->now));
            $this->assertEquals($decoratorClass, $decorated::class, "D3: {$name} → {$decoratorClass}");
            $this->assertEquals($capabilities($inner), $capabilities($decorated), "D3: {$name}: o decorador tem exatamente as capacidades do catálogo");
            $this->assertTrue($decorated->getInner() === $inner, "D3: {$name}: getInner()");
            $covered[implode('+', $capabilities($inner))] = true;
            if ($decorated instanceof IDocumentMatrixStateCatalog) {
                $this->assertTrue($decorated->findDocumentMatrixState('s')->inactiveGroups === ['off'] && $decorated->findDocumentMatrixState('s')->isInactive(), "D3: {$name}: o estado pelo cache");
                $this->assertEquals(1, $inner->reads['findDocumentMatrixState'] ?? 0, "D3: {$name}: uma leitura por chave");
            }
            if ($decorated instanceof IRuleStateCatalog) {
                $this->assertTrue(RulePrecedence::findRuleState($decorated, 's', 't')->isInactive(), "D3: {$name}: findRuleState() pelo cache");
            }
        }
        $this->assertCount(6, $covered, 'D3: as seis combinações são distintas');
        foreach ([CachedDocumentMatrixCatalog::class, CachedRuleTypeDocumentMatrixCatalog::class, CachedRuleStateDocumentMatrixCatalog::class] as $class) {
            $this->assertTrue((new \ReflectionClass($class))->isFinal(), "D3: {$class} é final");
        }
        $this->assertTrue(is_subclass_of(CachedRuleStateDocumentMatrixCatalog::class, CachedRuleStateCatalog::class) && is_subclass_of(CachedRuleTypeDocumentMatrixCatalog::class, CachedRuleTypeCatalog::class) && get_parent_class(CachedDocumentMatrixCatalog::class) === CachedRuleCatalog::class, 'D3: cada decorador da matriz é a subclasse do decorador sem ela');
        $this->assertFalse((new \ReflectionClass(CachedRuleStateCatalog::class))->isFinal(), 'D3: CachedRuleStateCatalog deixou de ser final');

        // Every catalog class of src/ (outside Cache/, found by reading the declarations) has its combination covered, and
        // decorate() keeps it
        $found = [];
        foreach (self::implementing('IRuleCatalog') as $declaration) {
            if (!$declaration['concrete'] || str_starts_with($declaration['class'], 'Antevemus\\ASpecification\\Cache\\')) {
                continue;
            }
            $this->assertTrue((new \ReflectionClass($declaration['class']))->implementsInterface(IRuleCatalog::class), "D3: {$declaration['class']} é um IRuleCatalog (reflexão)");
            $catalog = (new \ReflectionClass($declaration['class']))->newInstanceWithoutConstructor();
            $this->assertTrue(isset($covered[implode('+', $capabilities($catalog))]), "D3: a combinação de {$declaration['class']} está entre as seis");
            $this->assertEquals($capabilities($catalog), $capabilities(CachedRuleCatalog::decorate($catalog, new ArrayCache(fn(): int => $this->now))), "D3: decorate() mantém toda capacidade de {$declaration['class']}");
            $found[] = $declaration['class'];
        }
        sort($found);
        $this->assertEquals([InMemoryRuleCatalog::class, PdoRuleCatalog::class], $found, 'D3: os catálogos da lib');
    }

    private function testTheStateThroughTheCache(): void
    {
        $memory = self::memoryOf(
            [['id' => 1, 'code' => 'g1', 'scope' => 's', 'scenario' => 'x', 'sort_order' => 0, 'active' => 'Y', 'description' => 'Identity'], ['id' => 2, 'code' => 'g2', 'scope' => 's', 'scenario' => null, 'sort_order' => 0, 'active' => 'N', 'description' => null]],
            [['id' => 1, 'group_id' => 1, 'document_type_code' => 'A', 'requirement_mode' => 'all', 'alternative_set_code' => null, 'condition_expression' => null, 'sort_order' => 0, 'active' => 'Y'], ['id' => 2, 'group_id' => 1, 'document_type_code' => 'B', 'requirement_mode' => 'any', 'alternative_set_code' => 'ids', 'condition_expression' => null, 'sort_order' => 1, 'active' => 'N']]
        );
        $inner = new class ($memory) extends Module53DelegatingCatalog implements IRuleStateCatalog, IDocumentMatrixStateCatalog {
        };
        $cache = new ArrayCache(fn(): int => $this->now);
        $version = new class implements ICatalogVersion {
            public string $value = 'v1';

            public function catalogVersion(): string
            {
                return $this->value;
            }
        };
        $errors = new InMemoryFeatureFlagErrorReporter();
        $catalog = CachedRuleCatalog::decorate($inner, $cache, 60, $version, reporter: $errors);
        $miss = $catalog->findDocumentMatrixState('s', 'x');
        $hit = $catalog->findDocumentMatrixState('s', 'x');
        $this->assertEquals(1, $inner->reads['findDocumentMatrixState'], 'D3: uma leitura por chave');
        $this->assertTrue($miss == $memory->findDocumentMatrixState('s', 'x') && $hit == $miss, 'D3: o acerto é a mesma resposta (as exigências decodificadas, iguais)');
        $this->assertEquals(['active', ['g2'], ['["g1","B","ids"]'], 'Identity'], [$hit->kind->value, $hit->inactiveGroups, array_map(static fn(DocumentRequirementKey $key): string => $key->toString(), $hit->inactiveRequirements), $hit->rules[0]->getGroupDescription()], 'D3: o estado e a descrição voltam do cache');
        $this->assertTrue($hit->rules == $catalog->findDocumentRules('s', 'x'), 'D3: rules = findDocumentRules() pelo cache');
        $this->assertEquals([1, 1], [$inner->reads['findDocumentMatrixState'], $inner->reads['findDocumentRules']], 'D3: findDocumentRules() tem a sua chave');
        $catalog->findDocumentMatrixState('s');
        $catalog->findDocumentMatrixState('s', '');
        $this->assertEquals(3, $inner->reads['findDocumentMatrixState'], 'D3: o cenário na chave (null e "" à parte, como em findDocumentRules())');

        // The entries: the state has keys of its own, the entry of findDocumentRules() keeps its format
        $entries = [];
        foreach ($cache->keys() as $key) {
            $value = $cache->get($key);
            if (is_array($value) && array_key_exists('inactiveRequirements', $value)) {
                $entries['matrix'][$key] = $value;
            } elseif (is_array($value) && array_key_exists('documents', $value)) {
                $entries['documents'][$key] = $value;
            }
        }
        $this->assertTrue(count($entries['matrix'] ?? []) === 3 && count($entries['documents'] ?? []) === 1, 'D3: três entradas do estado e uma das exigências');
        $documentsEntry = array_values($entries['documents'])[0];
        $this->assertEquals(['documents'], array_keys($documentsEntry), 'D3: a entrada de findDocumentRules() é a de antes');
        $matrixKey = (string) array_key_first(array_filter($entries['matrix'], static fn(array $entry): bool => $entry['kind'] === 'active'));   // the one of ('s', 'x')
        $matrixEntry = $entries['matrix'][$matrixKey];
        $this->assertEquals(['kind', 'documents', 'inactiveGroups', 'inactiveRequirements'], array_keys($matrixEntry), 'D3: o formato do estado');
        $this->assertTrue($matrixEntry['documents'] === $documentsEntry['documents'] && $matrixEntry['inactiveRequirements'] === ['["g1","B","ids"]'] && $matrixEntry['kind'] === 'active', 'D3: as exigências no formato de findDocumentRules(), as chaves no texto canônico');
        $this->assertTrue(str_ends_with($matrixKey, '.s1') && !isset($entries['documents'][$matrixKey]), 'D3: o formato s1, uma chave própria');

        // A damaged entry is a miss, reported, and replaced
        $damaged = [
            'não é array' => 5,
            'estado desconhecido' => ['kind' => 'on'] + $matrixEntry,
            'sem estado' => array_diff_key($matrixEntry, ['kind' => true]),
            'sem grupos' => array_diff_key($matrixEntry, ['inactiveGroups' => true]),
            'grupo que não é texto' => ['inactiveGroups' => [12]] + $matrixEntry,
            'chave que não é texto' => ['inactiveRequirements' => [['g1', 'B', 'ids']]] + $matrixEntry,
            'chave fora do texto canônico' => ['inactiveRequirements' => ['["g1", "B", "ids"]']] + $matrixEntry,
            'exigência quebrada' => ['documents' => [['groupCode' => 'g1']]] + $matrixEntry,
            'exigências que não são lista' => ['documents' => ['a' => 1]] + $matrixEntry,
            'estado que não confere' => ['kind' => 'missing'] + $matrixEntry,
        ];
        $reads = $inner->reads['findDocumentMatrixState'];
        $reported = 0;
        foreach ($damaged as $name => $entry) {
            $cache->plant($matrixKey, $entry, 60);
            $catalog->forgetReportedFailures();
            $this->assertTrue($catalog->findDocumentMatrixState('s', 'x') == $miss, "D3: {$name}: a resposta vem do catálogo");
            $this->assertEquals(++$reads, $inner->reads['findDocumentMatrixState'], "D3: {$name}: miss");
            $this->assertEquals(++$reported, count($errors->entries()), "D3: {$name}: reportado");
            $this->assertEquals($matrixEntry, $cache->get($matrixKey), "D3: {$name}: a entrada foi substituída");
        }
        $this->assertTrue(str_contains($errors->entries()[1]['error']->getMessage(), 'the entry has no state of the document matrix') && str_contains($errors->entries()[9]['error']->getMessage(), 'the state of the document matrix is not valid'), 'D3: o motivo na mensagem');
        // The group codes and the requirement keys are both checked as text before the value is built, and the message of an
        // invalid state keeps its prefix and the reason of the value, in that order
        foreach ([4 => 'grupo que não é texto', 5 => 'chave que não é texto'] as $index => $name) {
            $this->assertTrue(str_contains($errors->entries()[$index]['error']->getMessage(), 'a group code or a requirement key is not a string'), "D3: {$name}: recusado como texto, antes do valor");
        }
        $this->assertTrue(str_contains($errors->entries()[9]['error']->getMessage(), 'the state of the document matrix is not valid: A document matrix state missing must be active'), 'D3: o prefixo e o motivo do valor, nessa ordem');

        // invalidate(), the version, a cache that fails
        $catalog->invalidate();
        $catalog->findDocumentMatrixState('s', 'x');
        $this->assertEquals(++$reads, $inner->reads['findDocumentMatrixState'], 'D3: invalidate() vale para a consulta nova');
        $version->value = 'v2';
        $catalog->findDocumentMatrixState('s', 'x');
        $catalog->findDocumentMatrixState('s', 'x');
        $this->assertEquals(++$reads, $inner->reads['findDocumentMatrixState'], 'D3: uma versão nova, uma leitura');
        $cache->failOn('get');
        $this->assertTrue($catalog->findDocumentMatrixState('s', 'x') == $miss, 'D3: cache que falha: a resposta vem do catálogo');
        $this->assertEquals(++$reads, $inner->reads['findDocumentMatrixState'], 'D3: cache que falha: uma leitura');
        $cache->heal();

        if (extension_loaded('pdo_sqlite')) {
            $pdo = self::sqlite();
            $pdo->exec("INSERT INTO document_requirement_group (id, code, scope, active) VALUES (1, 'off', 's', 'N')");
            $cached = CachedRuleCatalog::decorate(new PdoRuleCatalog($pdo), new ArrayCache(fn(): int => $this->now));
            $march = $cached->withAsOf(new DateTimeImmutable('2026-03-01'));
            $this->assertEquals(CachedRuleStateDocumentMatrixCatalog::class, $march::class, 'D3: withAsOf() mantém a classe');
            $this->assertTrue($march instanceof IDocumentMatrixStateCatalog && $march->findDocumentMatrixState('s')->inactiveGroups === ['off'] && $cached->findDocumentMatrixState('s')->isInactive(), 'D3: o estado sobre o PDO pelo cache, com e sem withAsOf()');
        }
    }

    // =====================================================================
    // D2/D4: the SQL
    // =====================================================================

    /**
     * The SQL of findDocumentRules() is the one of 2.17.0, byte for byte: eighteen statements (six configurations, three
     * scenarios each) recorded from the PdoRuleCatalog of 2.17.0 (main 58411e7) and hashed; three of them in full.
     */
    private function testSqlOfFindDocumentRulesIsThatOf2_17(): void
    {
        $pdo = new PdoRecordingPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        foreach (self::sqlConfigurations($pdo) as $catalog) {
            foreach ([null, '', 'x'] as $scenario) {
                try {
                    $catalog->findDocumentRules('s', $scenario);
                } catch (RuleEngineException) {
                    // the tables do not exist: only the text of the statement matters here
                }
            }
        }
        $this->assertCount(18, $pdo->statements, 'SQL: uma consulta por leitura');
        $this->assertEquals(self::SQL_2_17_SHA1, sha1(implode("\n", $pdo->statements)), 'SQL: findDocumentRules() é o de 2.17.0, byte a byte, nas dezoito consultas');
        $this->assertEquals(
            "SELECT g.code AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.sort_order AS sort_order, t.active AS active FROM document_requirement_group g INNER JOIN document_requirement t ON t.group_id = g.id WHERE g.active = 'Y' AND t.active = 'Y' AND g.scope = :scope AND (g.scenario = :scenario OR g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
            $pdo->statements[2],
            'SQL: o texto de 2.17.0 (com cenário)'
        );
        $this->assertEquals(
            "SELECT g.code AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.sort_order AS sort_order, t.active AS active, g.description AS group_description FROM document_requirement_group g INNER JOIN document_requirement t ON t.group_id = g.id WHERE g.active = 'Y' AND t.active = 'Y' AND g.scope = :scope AND (g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
            $pdo->statements[4],
            'SQL: o texto de 2.17.0 (com a descrição)'
        );
        $this->assertEquals(
            "SELECT g.cd AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.pos AS sort_order, t.on_flag AS active FROM grp g INNER JOIN req t ON t.group_id = g.pk WHERE g.on_flag = 'Y' AND t.on_flag = 'Y' AND g.scope = :scope AND (g.scenario = :scenario OR g.scenario IS NULL OR g.scenario = '') ORDER BY t.pos, g.pos, g.cd, t.pk",
            $pdo->statements[17],
            'SQL: o texto de 2.17.0 (nomes próprios)'
        );
    }

    private function testSqlOfTheMatrixRead(): void
    {
        $pdo = new PdoRecordingPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        foreach (self::sqlConfigurations($pdo) as $catalog) {
            try {
                $catalog->findDocumentMatrixState('s', 'x');
            } catch (RuleEngineException) {
                // the tables do not exist
            }
        }
        $this->assertCount(6, $pdo->statements, 'SQL: o estado da matriz numa consulta');
        $base = 'SELECT g.code AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.sort_order AS sort_order, t.active AS active';
        $tail = "t.id AS requirement_id, CASE WHEN g.active = 'Y' THEN 1 ELSE 0 END AS group_on, CASE WHEN t.active = 'Y' THEN 1 ELSE 0 END AS requirement_on FROM document_requirement_group g LEFT JOIN document_requirement t ON t.group_id = g.id WHERE g.scope = :scope AND (g.scenario = :scenario OR g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id";
        $this->assertEquals("{$base}, {$tail}", $pdo->statements[0], 'SQL: a lista de findDocumentRules(), o id e as duas chaves comparadas pelo banco, LEFT JOIN, sem active = \'Y\'');
        $this->assertEquals("{$base}, g.description AS group_description, {$tail}", $pdo->statements[1], 'SQL: com a descrição');
        $this->assertEquals(
            "SELECT g.cd AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.pos AS sort_order, t.on_flag AS active, t.pk AS requirement_id, CASE WHEN g.on_flag = 'Y' THEN 1 ELSE 0 END AS group_on, CASE WHEN t.on_flag = 'Y' THEN 1 ELSE 0 END AS requirement_on FROM grp g LEFT JOIN req t ON t.group_id = g.pk WHERE g.scope = :scope AND (g.scenario = :scenario OR g.scenario IS NULL OR g.scenario = '') ORDER BY t.pos, g.pos, g.cd, t.pk",
            $pdo->statements[5],
            'SQL: o mapa de colunas vale para a consulta nova'
        );
        $this->assertTrue(str_contains($pdo->statements[2], 'FROM main.document_requirement_group g LEFT JOIN main.document_requirement t') && str_contains($pdo->statements[3], 'FROM grupo_documento_obrigatorio g LEFT JOIN grupo_documento_obrigatorio_tipo t ON t.grupo_id = g.id') && str_contains($pdo->statements[3], "CASE WHEN g.active = 'Y'"), 'SQL: o schema e os nomes em português de 1.6.x');
        $this->assertTrue(str_contains($pdo->statements[4], ', g.descricao_grupo AS group_description, t.id AS requirement_id'), 'SQL: a descrição mapeada, antes das colunas novas');
    }

    // =====================================================================
    // D2 over PDO
    // =====================================================================

    private function testPdoSpecifics(PDO $pdo, string $label): void
    {
        self::migrate($pdo);
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope, scenario, sort_order, active, description) VALUES
            (1, 'pf_docs', 'person', 'pf', 1, 'Y', 'Identity'), (2, 'pf_off', 'person', 'pf', 2, 'N', NULL), (3, 'shared', 'person', NULL, 0, 'Y', ''),
            (4, 'empty', 'person', 'pj', 0, 'Y', NULL), (5, 'upper', 'PERSON', NULL, 0, 'N', NULL), (6, 'upper_on', 'PERSON', NULL, 0, 'Y', NULL)");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code, requirement_mode, alternative_set_code, sort_order, active) VALUES
            (1, 1, 'id_card', 'all', NULL, 2, 'Y'), (2, 1, 'cnh', 'one_of_set', 'ids', 1, 'Y'), (3, 1, 'photo', 'all', NULL, 0, 'N'), (4, 1, 'photo', 'all', NULL, 0, 'N'),
            (5, 2, 'income', 'all', NULL, 0, 'Y'), (6, 3, 'address', 'all', NULL, 3, 'N'), (7, 3, 'tax', 'all', NULL, 1, 'Y'), (8, 6, 'upper_doc', 'all', NULL, 0, 'Y')");
        foreach (['sem descrição' => new PdoRuleCatalog($pdo), 'com descrição' => new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17)] as $mapping => $catalog) {
            $pf = $catalog->findDocumentMatrixState('person', 'pf');
            $this->assertTrue($pf->rules == $catalog->findDocumentRules('person', 'pf'), "PDO {$label} {$mapping}: rules = findDocumentRules()");
            $this->assertEquals(['tax', 'cnh', 'id_card'], array_map(static fn(IDocumentRuleDefinition $d): string => $d->getDocumentTypeCode(), $pf->rules), "PDO {$label} {$mapping}: as exigências na ordem de findDocumentRules()");
            $this->assertEquals(['active', ['pf_off'], ['["pf_docs","photo",null]', '["shared","address",null]']], [$pf->kind->value, $pf->inactiveGroups, array_map(static fn(DocumentRequirementKey $key): string => $key->toString(), $pf->inactiveRequirements)], "PDO {$label} {$mapping}: a chave de duas linhas listada uma vez; a exigência do grupo desligado não");
            $this->assertEquals($mapping === 'com descrição' ? [null, 'Identity', 'Identity'] : [null, null, null], array_map(static fn(DocumentRuleDefinition $d): ?string => $d->getGroupDescription(), $pf->rules), "PDO {$label} {$mapping}: a descrição do grupo, '' = null");
            $pj = $catalog->findDocumentMatrixState('person', 'pj');
            $this->assertEquals(['active', ['tax'], [], ['address']], [$pj->kind->value, array_map(static fn(DocumentRuleDefinition $d): string => $d->getDocumentTypeCode(), $pj->rules), $pj->inactiveGroups, array_map(static fn(DocumentRequirementKey $key): string => $key->documentTypeCode, $pj->inactiveRequirements)], "PDO {$label} {$mapping}: o grupo vazio não muda nada");
            $this->assertEquals(['missing', [], []], [$catalog->findDocumentMatrixState('company')->kind->value, $catalog->findDocumentMatrixState('company')->inactiveGroups, $catalog->findDocumentMatrixState('company')->rules], "PDO {$label} {$mapping}: nenhum grupo");
            $upper = $catalog->findDocumentMatrixState('person');
            $this->assertTrue($upper->rules == $catalog->findDocumentRules('person') && !in_array('upper', $upper->inactiveGroups, true), "PDO {$label} {$mapping}: o escopo de outra caixa fica de fora, como em findDocumentRules() (mesmo onde o banco o compara sem caixa)");
        }
        $empty = new PdoRuleCatalog($pdo);
        $pdo->exec('DELETE FROM document_requirement');
        $this->assertEquals(['inactive', ['pf_off']], [$empty->findDocumentMatrixState('person', 'pf')->kind->value, $empty->findDocumentMatrixState('person', 'pf')->inactiveGroups], "PDO {$label}: só grupos sem exigência, um desligado: LEFT JOIN");
        $this->assertTrue($empty->findDocumentMatrixState('person', 'pj')->isMissing(), "PDO {$label}: só grupos ligados sem exigência: Missing");
        $this->assertThrows(RuleEngineException::class, fn() => (new PdoRuleCatalog($pdo, columns: ['group_description' => 'no_such_column']))->findDocumentMatrixState('person'), "PDO {$label}: coluna que não existe falha como consulta");
    }

    // =====================================================================
    // D4: the property
    // =====================================================================

    /**
     * Generated matrices (seed $seed): every query of the grid answered by every catalog of the pool equals the oracle,
     * and `rules` equals findDocumentRules() of the same catalog.
     */
    private function property(int $seed, ?PDO $pdo, string $label): void
    {
        mt_srand($seed);
        $codes = range(1, self::GROUPS_PER_SEED);
        shuffle($codes);
        $ids = range(1, self::GROUPS_PER_SEED * 4);
        shuffle($ids);
        $groups = [];
        $requirements = [];
        foreach ($codes as $i => $n) {
            $groupId = 100 + $i;
            $groups[] = [
                'id' => $groupId,
                'code' => sprintf('g%02d', $n),
                'scope' => ['s1', 's2', 's3', 's4', 's5', 's6'][mt_rand(0, 5)],
                'scenario' => [null, '', 'pf', 'pf', 'pj', 'pj', 'x', 'x'][mt_rand(0, 7)],
                'sort_order' => mt_rand(0, 3),
                'active' => mt_rand(0, 4) === 0 ? 'N' : 'Y',
                'description' => [null, '', 'Group ' . $n][mt_rand(0, 2)],
            ];
            $types = ['id_card', 'payslip', 'tax', 'address', 'photo', 'cnh'];
            shuffle($types);
            for ($j = 0, $count = [0, 0, 1, 1, 2, 3][mt_rand(0, 5)]; $j < $count; $j++) {
                $set = [null, null, 'ids', 'income'][mt_rand(0, 3)];
                $requirements[] = [
                    'id' => array_pop($ids),
                    'group_id' => $groupId,
                    'document_type_code' => $types[$j],
                    'requirement_mode' => $set === null ? 'all' : ['any', 'one_of_set'][mt_rand(0, 1)],
                    'alternative_set_code' => $set,
                    'condition_expression' => null,
                    'sort_order' => mt_rand(0, 3),
                    'active' => mt_rand(0, 2) === 0 ? 'N' : 'Y',
                ];
            }
        }
        $grid = [];
        foreach (['s1', 's2', 's3', 's4', 's5', 's6', 'none'] as $scope) {
            foreach ([null, '', 'pf', 'pj', 'x', 'zz'] as $scenario) {
                $grid[] = [$scope, $scenario];
            }
        }

        $catalogs = [];   // label => [catalog, described]
        $memory = self::memoryOf($groups, $requirements);
        $catalogs['memória'] = [$memory, true];
        $withCache = interface_exists(CacheInterface::class);
        if ($withCache) {
            $catalogs['cache(memória)'] = [CachedRuleCatalog::decorate($memory, new ArrayCache(fn(): int => $this->now)), true];
            $catalogs['cache de tipos(memória)'] = [new CachedRuleTypeDocumentMatrixCatalog($memory, new ArrayCache(fn(): int => $this->now)), true];
            $catalogs['cache simples(memória)'] = [new CachedDocumentMatrixCatalog($memory, new ArrayCache(fn(): int => $this->now)), true];
        }
        if ($pdo !== null) {
            self::migrate($pdo);
            $plain = self::pdoOf($pdo, $groups, $requirements);
            $described = new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17);
            $catalogs['PDO'] = [$plain, false];
            $catalogs['PDO com descrição'] = [$described, true];
            $catalogs['PDO asOf'] = [$plain->withAsOf(new DateTimeImmutable('2026-03-01')), false];
            if ($withCache) {
                $catalogs['cache(PDO com descrição)'] = [CachedRuleCatalog::decorate($described, new ArrayCache(fn(): int => $this->now)), true];
                $catalogs['cache(PDO) asOf'] = [CachedRuleCatalog::decorate($plain, new ArrayCache(fn(): int => $this->now))->withAsOf(new DateTimeImmutable('2026-03-01')), false];
            }
        }

        foreach ([1, 2] as $pass) {   // the second pass reads the cached catalogs from their entries
            foreach ($grid as [$scope, $scenario]) {
                $expected = ['described' => self::oracle($groups, $requirements, $scope, $scenario, true), 'plain' => self::oracle($groups, $requirements, $scope, $scenario, false)];
                foreach ($catalogs as $name => [$catalog, $withDescription]) {
                    $state = $catalog->findDocumentMatrixState($scope, $scenario);
                    $got = [
                        $state->kind->value,
                        array_map(self::projection(...), $state->rules),
                        $state->inactiveGroups,
                        array_map(static fn(DocumentRequirementKey $key): string => self::keyText($key->groupCode, $key->documentTypeCode, $key->alternativeSetCode), $state->inactiveRequirements),
                    ];
                    $this->assertEquals($expected[$withDescription ? 'described' : 'plain'], $got, sprintf('D4 %s semente %d %s: oráculo (%s/%s)', $label, $seed, $name, $scope, var_export($scenario, true)));
                    $this->assertTrue($state->rules == $catalog->findDocumentRules($scope, $scenario), "D4 {$label} semente {$seed} {$name}: rules = findDocumentRules() ({$scope}/" . var_export($scenario, true) . ')');
                    $this->exercised[$catalog::class] = true;
                }
            }
        }
        foreach ($grid as [$scope, $scenario]) {
            [$kind, $rules, $offGroups, $offRequirements] = self::oracle($groups, $requirements, $scope, $scenario, false);
            $applicable = array_filter($groups, static fn(array $g): bool => self::applies($g, $scope, $scenario));
            $case = match ($kind) {
                'active' => $offGroups !== [] || $offRequirements !== [] ? 'active com desligadas' : 'active',
                'inactive' => $offGroups !== [] ? ($offRequirements !== [] ? 'inactive: grupo e exigência' : 'inactive: grupo') : 'inactive: exigência',
                default => $applicable === [] ? 'missing: sem grupo' : 'missing: só grupos vazios',
            };
            $this->totals[$label][$case] = ($this->totals[$label][$case] ?? 0) + 1;
        }
        $kinds = array_map(static fn(array $q): string => self::oracle($groups, $requirements, $q[0], $q[1], false)[0], $grid);
        $this->assertTrue(count(array_unique($kinds)) === 3, "D4 {$label} semente {$seed}: os três estados aparecem");
    }

    /**
     * The state of the matrix over the raw rows, written apart from the library: [kind, the requirements that apply as
     * text, the codes of the groups switched off, the keys of the requirements switched off as text].
     *
     * @param list<array<string, mixed>> $groups
     * @param list<array<string, mixed>> $requirements
     * @return array{string, list<string>, list<string>, list<string>}
     */
    private static function oracle(array $groups, array $requirements, string $scope, ?string $scenario, bool $described): array
    {
        $byId = [];
        foreach ($groups as $group) {
            $byId[$group['id']] = $group;
        }
        $rules = [];
        $offRequirements = [];
        foreach (self::inSqlOrder($groups, $requirements) as $requirement) {
            $group = $byId[$requirement['group_id']];
            if (!self::applies($group, $scope, $scenario) || $group['active'] !== 'Y') {
                continue;
            }
            if ($requirement['active'] === 'Y') {
                $description = $described && ($group['description'] ?? '') !== '' ? $group['description'] : null;
                $rules[] = implode('|', [$group['code'], $requirement['document_type_code'], $requirement['alternative_set_code'] ?? '-', $requirement['requirement_mode'], $requirement['sort_order'], ($group['scenario'] ?? '') === '' ? '-' : $group['scenario'], $description ?? '-']);
            } else {
                $offRequirements[] = [$group['code'], $requirement['document_type_code'], $requirement['alternative_set_code']];
            }
        }
        $offGroups = [];
        foreach ($groups as $group) {
            if (self::applies($group, $scope, $scenario) && $group['active'] !== 'Y') {
                $offGroups[] = $group['code'];
            }
        }
        sort($offGroups, SORT_STRING);
        usort($offRequirements, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2] !== null, (string) $a[2]] <=> [$b[0], $b[1], $b[2] !== null, (string) $b[2]]);
        $offRequirements = array_values(array_unique(array_map(static fn(array $k): string => self::keyText(...$k), $offRequirements)));
        $kind = $rules !== [] ? 'active' : ($offGroups !== [] || $offRequirements !== [] ? 'inactive' : 'missing');

        return [$kind, $rules, $offGroups, $offRequirements];
    }

    /** Whether a group applies to the scope and the scenario (null or '' = only the groups without scenario). */
    private static function applies(array $group, string $scope, ?string $scenario): bool
    {
        $own = ($group['scenario'] ?? '') === '' ? null : $group['scenario'];

        return $group['scope'] === $scope && ($own === null || ($scenario !== null && $scenario !== '' && $own === $scenario));
    }

    private static function projection(IDocumentRuleDefinition $d): string
    {
        $description = $d instanceof IDescribedDocumentRuleDefinition ? $d->getGroupDescription() : null;

        return implode('|', [$d->getGroupCode(), $d->getDocumentTypeCode(), $d->getAlternativeSetCode() ?? '-', $d->getRequirementMode()->value, $d->getSortOrder(), $d->getScenario() ?? '-', $description ?? '-']);
    }

    private static function keyText(string $group, string $type, ?string $set): string
    {
        return "{$group}/{$type}/" . ($set ?? '∅');
    }

    /**
     * The requirements in the order of the query: their sort order, the sort order of the group, the code of the group,
     * their id.
     *
     * @return list<array<string, mixed>>
     */
    private static function inSqlOrder(array $groups, array $requirements): array
    {
        $byId = [];
        foreach ($groups as $group) {
            $byId[$group['id']] = $group;
        }
        usort($requirements, static fn(array $a, array $b): int => [$a['sort_order'], $byId[$a['group_id']]['sort_order'], $byId[$a['group_id']]['code'], $a['id']]
            <=> [$b['sort_order'], $byId[$b['group_id']]['sort_order'], $byId[$b['group_id']]['code'], $b['id']]);

        return $requirements;
    }

    /** An InMemoryRuleCatalog of the rows: every group declared, every requirement in the order of the query. */
    private static function memoryOf(array $groups, array $requirements): InMemoryRuleCatalog
    {
        $catalog = new InMemoryRuleCatalog();
        $byId = [];
        foreach ($groups as $group) {
            $catalog->addDocumentGroup($group['code'], $group['scope'], $group['scenario'], $group['active'] === 'Y');
            $byId[$group['id']] = $group;
        }
        foreach (self::inSqlOrder($groups, $requirements) as $r) {
            $group = $byId[$r['group_id']];
            $catalog->addDocumentRule(DocumentRuleDefinition::fromArray([
                'group_code' => $group['code'],
                'scope' => $group['scope'],
                'scenario' => $group['scenario'],
                'document_type_code' => $r['document_type_code'],
                'requirement_mode' => $r['requirement_mode'],
                'alternative_set_code' => $r['alternative_set_code'],
                'condition_expression' => $r['condition_expression'],
                'sort_order' => $r['sort_order'],
                'active' => $r['active'],
                'group_description' => $group['description'] ?? null,
            ]));
        }

        return $catalog;
    }

    /** A PdoRuleCatalog over the rows, written to the tables of the reference DDL (emptied first). */
    private static function pdoOf(PDO $pdo, array $groups, array $requirements): PdoRuleCatalog
    {
        $pdo->exec('DELETE FROM document_requirement');
        $pdo->exec('DELETE FROM document_requirement_group');
        $insert = $pdo->prepare('INSERT INTO document_requirement_group (id, code, scope, scenario, sort_order, active) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($groups as $g) {
            $insert->execute([$g['id'], $g['code'], $g['scope'], $g['scenario'], $g['sort_order'], $g['active']]);
        }
        if (self::hasDescription($pdo)) {
            $describe = $pdo->prepare('UPDATE document_requirement_group SET description = ? WHERE id = ?');
            foreach ($groups as $g) {
                $describe->execute([$g['description'] ?? null, $g['id']]);
            }
        }
        $insert = $pdo->prepare('INSERT INTO document_requirement (id, group_id, document_type_code, requirement_mode, alternative_set_code, condition_expression, sort_order, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($requirements as $r) {
            $insert->execute([$r['id'], $r['group_id'], $r['document_type_code'], $r['requirement_mode'], $r['alternative_set_code'], $r['condition_expression'], $r['sort_order'], $r['active']]);
        }

        return new PdoRuleCatalog($pdo);
    }

    // =====================================================================
    // D5: example 22.5
    // =====================================================================

    private function testExample225(): void
    {
        $pdo = self::sqlite();

        // DOC 22.5 >>>
        // $pdo: the tables of resources/sql/rule_catalog.ansi.sql
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope, scenario, active) VALUES
    (1, 'pf_docs', 'person', 'pf', 'Y'),
    (2, 'pj_docs', 'person', 'pj', 'N'),
    (3, 'pj_partners', 'person', 'pj', 'Y'),
    (4, 'foreign_docs', 'person', 'foreigner', 'Y')");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code, active) VALUES
    (1, 1, 'id_card', 'Y'),
    (2, 1, 'proof_of_address', 'N'),
    (3, 2, 'articles_of_association', 'Y'),
    (4, 3, 'partner_id', 'N')");

        $catalog = new PdoRuleCatalog($pdo);

        $pf = $catalog->findDocumentMatrixState('person', 'pf');
        $r1 = $pf->kind;
        $r2 = $pf->rules == $catalog->findDocumentRules('person', 'pf');
        $r3 = $pf->inactiveRequirements[0]->label();

        $pj = $catalog->findDocumentMatrixState('person', 'pj');
        $r4 = $pj->kind;
        $r5 = $pj->inactiveGroups;
        $r6 = $pj->inactiveRequirements[0]->toString();
        $r7 = $catalog->findDocumentRules('person', 'pj');

        $message = fn(string $scenario): ?string => match ($catalog->findDocumentMatrixState('person', $scenario)->kind) {
            RuleStateKind::Active => null,
            RuleStateKind::Inactive => 'No document is required.',
            RuleStateKind::Missing => 'Document requirements are not configured.',
        };
        $r8 = $message('pj');
        $r9 = $message('foreigner');
        $r10 = $message('mei');
        // <<< DOC 22.5
        $this->assertTranscribed('22.5', 'DOC 22.5', 2);
        $this->assertEquals([RuleStateKind::Active, true, 'Document requirement "proof_of_address" of group "pf_docs"'], [$r1, $r2, $r3], 'exemplo 22.5: a PF exige, e diz o que foi desligado');
        $this->assertEquals([RuleStateKind::Inactive, ['pj_docs'], '["pj_partners","partner_id",null]', []], [$r4, $r5, $r6, $r7], 'exemplo 22.5: a PJ desligada, a mesma lista vazia');
        $this->assertEquals(['No document is required.', 'Document requirements are not configured.', 'Document requirements are not configured.'], [$r8, $r9, $r10], 'exemplo 22.5: as três mensagens');
        $this->assertTrue($catalog->findDocumentRules('person', 'foreigner') === $r7 && $catalog->findDocumentRules('person', 'mei') === $r7, 'exemplo 22.5: findDocumentRules() não as distingue');
    }

    private function testExampleIsTheSameInBothLanguages(): void
    {
        $root = dirname(__DIR__, 2);
        $english = ReadmeBlocks::of("{$root}/docs/en/" . self::PAGE, '22.5');
        $portuguese = ReadmeBlocks::of("{$root}/docs/pt-BR/" . self::PAGE, '22.5');
        $this->assertCount(1, $english, 'um bloco PHP no exemplo 22.5 (EN)');
        $this->assertCount(1, $portuguese, 'um bloco PHP no exemplo 22.5 (pt-BR)');
        $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), 'exemplo 22.5: bloco igual fora os comentários');
        $text = (string) file_get_contents("{$root}/docs/en/" . self::PAGE) . (string) file_get_contents("{$root}/docs/pt-BR/" . self::PAGE);
        foreach (['docs/addenda', 'docs/contratos', '_reversa'] as $internal) {
            $this->assertFalse(str_contains($text, $internal), self::PAGE . ": nada interno ({$internal})");
        }
    }

    /**
     * The code between the markers is the block of the example, token by token, with an expression the page shows bare
     * kept as `$rN = <expression>`; the `use` lines of the block are imports of this file (as in Module 51).
     */
    private function assertTranscribed(string $number, string $name, int $imports): void
    {
        $source = (string) file_get_contents(__FILE__);
        $start = strpos($source, "// {$name} >>>\n");
        $end = strpos($source, "// <<< {$name}\n");
        $this->assertTrue($start !== false && $end !== false && $end > $start, "transcrição {$name} marcada");
        $tokens = ReadmeBlocks::codeTokens(substr($source, (int) $start, (int) $end - (int) $start));
        $transcribed = [];
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            if (preg_match('/^\$r\d+$/', $tokens[$i]) === 1 && ($tokens[$i + 1] ?? null) === '=') {
                $i++;
                continue;
            }
            $transcribed[] = $tokens[$i];
        }
        $block = ReadmeBlocks::of(dirname(__DIR__, 2) . '/docs/en/' . self::PAGE, $number)[0] ?? '';
        preg_match_all('/^use ([^;]+);$/m', $block, $uses);
        $this->assertCount($imports, $uses[1], "{$name}: imports");
        foreach ($uses[1] as $import) {
            $this->assertTrue(str_contains($source, "\nuse {$import};\n"), "{$name}: {$import} é importado por este arquivo também");
        }
        $code = ReadmeBlocks::codeTokens((string) preg_replace('/^use [^;]+;$/m', '', $block));
        $this->assertTrue(count($code) > 30 && $transcribed === $code, sprintf('%s: a transcrição é o código da página (%d tokens transcritos, %d na página)', $name, count($transcribed), count($code)));
    }

    // =====================================================================
    // The coverage guards
    // =====================================================================

    private function testCoverageGuard(bool $withPdo): void
    {
        $root = dirname(__DIR__, 2);
        $folder = $root . '/src';
        $source = (string) file_get_contents(__FILE__);

        // 1. The pool of the property: every concrete class of src/ implementing IDocumentMatrixStateCatalog, found by
        // reading the declarations (an implements of it, or an extends of such a class)
        $concrete = [];
        foreach (self::implementing('IDocumentMatrixStateCatalog') as $declaration) {
            if ($declaration['concrete']) {
                $concrete[] = $declaration['class'];
            }
        }
        sort($concrete);
        $pool = self::POOL;
        sort($pool);
        $this->assertEquals($pool, $concrete, 'guarda: toda classe concreta da lib com IDocumentMatrixStateCatalog está no pool da propriedade');
        foreach ($concrete as $class) {
            $this->assertTrue((new \ReflectionClass($class))->implementsInterface(IDocumentMatrixStateCatalog::class), "guarda: {$class} implementa a capacidade (reflexão)");
            $cacheClass = str_starts_with($class, 'Antevemus\\ASpecification\\Cache\\');
            if ((!$cacheClass || interface_exists(CacheInterface::class)) && ($class !== PdoRuleCatalog::class || $withPdo)) {
                $this->assertTrue(isset($this->exercised[$class]), "guarda: {$class} respondeu à propriedade");
            }
        }

        // 2. The files: every file of src/ at @version 2.18.0 that names forward 068 is declared here
        $touched = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if (str_contains($code, '@version    2.18.0') && str_contains($code, 'forward 068')) {
                $touched[] = substr($file->getPathname(), strlen($folder) + 1, -4);
            }
        }
        sort($touched);
        $declared = [...self::NEW_FILES, ...self::CHANGED_FILES];
        sort($declared);
        $this->assertEquals($declared, $touched, 'guarda: todo arquivo de src/ em @version 2.18.0 do forward 068 está declarado aqui, novo ou mudado');
        $infection = (string) file_get_contents($root . '/infection.json5');
        preg_match_all('/^\s*"(~[^\n]*~)",?$/m', $infection, $excludes);
        $patterns = array_map(static fn(string $quoted): string => (string) json_decode('"' . $quoted . '"'), $excludes[1]);
        $this->assertTrue($patterns !== [], 'guarda: os excludes do infection.json5');
        foreach ($declared as $file) {
            $class = 'Antevemus\\ASpecification\\' . str_replace('/', '\\', $file);
            $code = (string) file_get_contents("{$folder}/{$file}.php");
            $this->assertTrue(str_contains($source, "\nuse {$class};\n"), "{$class} é importado por este módulo");
            $loaded = class_exists($class, false) || interface_exists($class, false) || enum_exists($class, false);
            $this->assertTrue($loaded || (!$withPdo && str_contains($file, 'Pdo')) || (!interface_exists(CacheInterface::class) && str_starts_with($file, 'Cache/')), "{$class} foi carregado por este módulo");
            $new = in_array($file, self::NEW_FILES, true);
            $this->assertTrue(str_contains($code, 'declare(strict_types=1);') && ($new ? str_contains($code, '2.18.0, forward 068, D') : str_contains($code, '2.18.0') && str_contains($code, 'forward 068')), "{$file}: strict types, e o docblock diz o que a 2.18.0 trouxe");
            foreach ($patterns as $pattern) {
                $this->assertTrue(preg_match($pattern, $file . '.php') === 0, "{$file}: no escopo de mutação (fora de {$pattern})");
            }
        }
    }

    // =====================================================================
    // Support
    // =====================================================================

    /**
     * The class and interface declarations of src/, by short name: the class, whether it is concrete, its parents (short
     * names), read from the source as in Module 51.
     *
     * @return array<string, array{class: string, concrete: bool, parents: list<string>}>
     */
    private static function declarations(): array
    {
        $declarations = [];
        $folder = dirname(__DIR__, 2) . '/src';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            if (preg_match('/^namespace ([^;]+);/m', $code, $namespace) !== 1) {
                continue;
            }
            if (preg_match_all('/^((?:final |abstract |readonly )*)(class|interface) (\w+)(?: extends ([\w\\\\, ]+?))?(?: implements ([\w\\\\, ]+))?\s*$/m', $code, $found, PREG_SET_ORDER) > 0) {
                foreach ($found as $declaration) {
                    $parents = array_filter(array_map('trim', explode(',', ($declaration[4] ?? '') . ',' . ($declaration[5] ?? ''))));
                    $declarations[$declaration[3]] = [
                        'class' => $namespace[1] . '\\' . $declaration[3],
                        'concrete' => $declaration[2] === 'class' && !str_contains($declaration[1], 'abstract'),
                        'parents' => array_values(array_map(static fn(string $p): string => substr((string) strrchr('\\' . $p, '\\'), 1), $parents)),
                    ];
                }
            }
        }

        return $declarations;
    }

    /**
     * The declarations of src/ that implement an interface (by its short name): an implements of it, of an interface that
     * extends it, or an extends of such a class.
     *
     * @return list<array{class: string, concrete: bool, parents: list<string>}>
     */
    private static function implementing(string $interface): array
    {
        $declarations = self::declarations();
        $implementing = [$interface => true];
        do {
            $grew = false;
            foreach ($declarations as $short => $declaration) {
                if (!isset($implementing[$short]) && array_intersect($declaration['parents'], array_keys($implementing)) !== []) {
                    $implementing[$short] = true;
                    $grew = true;
                }
            }
        } while ($grew);
        $found = [];
        foreach (array_keys($implementing) as $short) {
            if (isset($declarations[$short])) {
                $found[] = $declarations[$short];
            }
        }

        return $found;
    }

    /**
     * Six configurations of PdoRuleCatalog: the reference names, the description mapped, a schema, the Portuguese names
     * of 1.6.x, with the description too, and names of one's own.
     *
     * @return list<PdoRuleCatalog>
     */
    private static function sqlConfigurations(PDO $pdo): array
    {
        return [
            new PdoRuleCatalog($pdo),
            new PdoRuleCatalog($pdo, '', PdoRuleCatalog::DEFAULT_TABLES, PdoRuleCatalog::COLUMNS_SINCE_2_17),
            new PdoRuleCatalog($pdo, 'main'),
            new PdoRuleCatalog($pdo, '', PdoRuleCatalog::legacyPortugueseTables(), PdoRuleCatalog::legacyPortugueseColumns()),
            new PdoRuleCatalog($pdo, '', PdoRuleCatalog::legacyPortugueseTables(), PdoRuleCatalog::legacyPortugueseColumns() + ['group_description' => 'descricao_grupo']),
            new PdoRuleCatalog($pdo, '', ['group' => 'grp', 'requirement' => 'req'], ['active' => 'on_flag', 'sort_order' => 'pos', 'id' => 'pk', 'code' => 'cd']),
        ];
    }

    /** The tables of the reference DDL in a SQLite in memory. */
    private static function sqlite(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::loadDdl($pdo);

        return $pdo;
    }

    private static function loadDdl(PDO $pdo): void
    {
        $lines = array_filter(explode("\n", (string) file_get_contents(self::DDL)), static fn(string $line): bool => !str_starts_with(ltrim($line), '--'));
        foreach (explode(';', implode("\n", $lines)) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    }

    /** Runs the migration 2.17.0 of the header of the DDL (the description of a group), as written there, once. */
    private static function migrate(PDO $pdo): void
    {
        if (self::hasDescription($pdo)) {
            return;
        }
        if (preg_match('/^--   (ALTER TABLE document_requirement_group ADD COLUMN description [^;]+);/m', (string) file_get_contents(self::DDL), $alter) !== 1) {
            throw new RuntimeException('the migration 2.17.0 is not in the header of the DDL');
        }
        $pdo->exec($alter[1]);
    }

    private static function hasDescription(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT description FROM document_requirement_group WHERE 1 = 0');

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    private static function resetSchema(PDO $pdo): void
    {
        self::dropSchema($pdo);
        self::loadDdl($pdo);
    }

    private static function dropSchema(PDO $pdo): void
    {
        foreach (['document_requirement', 'document_requirement_group', 'business_rule'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private static function connectFromEnvironment(string $family): ?PDO
    {
        $prefix = 'ASPEC_PDO_' . strtoupper($family);
        $dsn = (string) getenv($prefix . '_DSN');
        if ($dsn === '') {
            return null;
        }
        $user = (string) getenv($prefix . '_USER');
        $password = (string) getenv($prefix . '_PASSWORD');

        return new PDO($dsn, $user === '' ? null : $user, $password === '' ? null : $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
