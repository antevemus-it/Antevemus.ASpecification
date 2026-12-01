<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Unit;

use Antevemus\ASpecification\Cache\CachedRuleCatalog;
use Antevemus\ASpecification\Cache\CachedRuleStateCatalog;
use Antevemus\ASpecification\Cache\CachedRuleStateDocumentMatrixCatalog;
use Antevemus\ASpecification\Cache\CachedRuleTypeCatalog;
use Antevemus\ASpecification\Cache\ICatalogVersion;
use Antevemus\ASpecification\Cache\MemoizedCatalogVersion;
use Antevemus\ASpecification\Cache\PdoCatalogVersion;
use Antevemus\ASpecification\Contracts\Engine\IDescribedDocumentRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IDocumentRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleDefinition;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleTypeCatalog;
use Antevemus\ASpecification\Engine\DocumentRequirementMode;
use Antevemus\ASpecification\Engine\DocumentRuleDefinition;
use Antevemus\ASpecification\Engine\Exceptions\LegacyVocabularyException;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;
use Antevemus\ASpecification\Engine\PdoRuleCatalog;
use Antevemus\ASpecification\Engine\RuleDefinition;
use Antevemus\ASpecification\Engine\RulePrecedence;
use Antevemus\ASpecification\Engine\RuleRestriction;
use Antevemus\ASpecification\Engine\RuleState;
use Antevemus\ASpecification\Engine\RuleStateKind;
use Antevemus\ASpecification\FeatureFlags\InMemoryFeatureFlagErrorReporter;
use Antevemus\ASpecification\Tests\Support\ArrayCache;
use Antevemus\ASpecification\Tests\Support\CountingRuleCatalog;
use Antevemus\ASpecification\Tests\Support\PdoRecordingPdo;
use Antevemus\ASpecification\Tests\Support\ReadmeBlocks;
use Antevemus\ASpecification\Tests\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use PDO;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * Module51_RuleStateAndCatalogVersionTest - Forward 066 (2.17.0): the state of a rule (on, off or missing), the label
 * of a document group and the version of the catalog read once per window.
 *
 * - D1: IRuleStateCatalog::findRulesByTypeWithInactive() in memory and over PDO (one query, its SQL pinned, the window
 *   of withAsOf() for the inactive rows only, `active` read in the row), the refusals (Portuguese keys, a date that is
 *   not a date, even over an empty catalog);
 * - D2: RulePrecedence::findRuleState() and RuleState: the decision of the forward case by case, the invariant
 *   `findRuleState()->rule` = findRule(), Active read in one query (a spy: the state read is not made, `inactive`
 *   empty; decision of the coordinator), a catalog without the capability refused before any read, the value object
 *   that refuses an inconsistent state;
 * - D3: CachedRuleCatalog::decorate() keeps the capability (CachedRuleStateCatalog, still a CachedRuleTypeCatalog),
 *   one read per key, a key of its own, filters the catalog refuses not cached, withAsOf() keeps the class;
 * - D4: RulePrecedence::restrictionOf() and the precedence unchanged;
 * - D5: IDescribedDocumentRuleDefinition, DocumentRuleDefinition::fromArray(), PdoRuleCatalog::COLUMNS_SINCE_2_17 (the
 *   migration of the header of the DDL run as written, a real name of its own, null = absent, the message of 2.12.0),
 *   the cache (the description stored only when present, an entry of 2.16.0 read back without it, a wrong type a miss);
 * - D6: MemoizedCatalogVersion: the window, its boundary, forget(), 0 = every call, a failure never memoized, the
 *   injected clock (and one that goes back), through CachedRuleCatalog;
 * - D7: the property: catalogs generated from the seeds SEEDS (active and inactive rules, out of their window, with and
 *   without scenario, product and plan, global and of other scopes), every query of a grid answered by every catalog of
 *   the pool (memory, PDO over SQLite, PDO withAsOf(), the cache over each) equal to an oracle written apart from the
 *   library (the decision of D2 over the raw rows), `findRuleState()->rule` = findRule() always, the lists of D1 equal
 *   between memory and PDO; the coverage guard of the pool (every concrete class of src/ implementing IRuleStateCatalog,
 *   found by reading the source, is in the pool and was exercised); the SQL of findRules(), findRulesByType(),
 *   findRuleByCode() and findDocumentRules() without the new mapping pinned to the text of 2.16.0; with
 *   ASPEC_PDO_{PGSQL,MYSQL,MARIADB}_DSN, the property and the description over PostgreSQL, MySQL and MariaDB;
 * - D8: examples 22.4 and 23.2 run as written, the same code in both languages;
 * - the coverage guard of the files: every file of src/ at `@version 2.17.0` that names forward 066 is declared here,
 *   imported, loaded, and the new ones are in the mutation scope.
 *
 * Since 2.18.0 (forward 068, D1) the decision of findRuleState() is the one of the generic rule: only a candidate without
 * plan and product decides between Missing (active out of its window) and Inactive (switched off). The oracle of D7 and
 * the cases it changes were rewritten for it (one case of testDecisionCaseByCase(): a plan rule active out of its window
 * with the generic one switched off is now Inactive); the oracle of 2.17.0 stays below, as the negative control: it
 * rejects the implementation in the two cases that changed, named and in the property. The decorator of the two catalogs
 * of the library is now CachedRuleStateDocumentMatrixCatalog (forward 068, D3), a CachedRuleStateCatalog that also keeps
 * the state of the document matrix: the pool lists it, and CachedRuleStateCatalog, no longer final, answers the property
 * built by hand. The guard of the files accepts the files of forward 066 changed again in 2.18.0.
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Unit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class Module51_RuleStateAndCatalogVersionTest extends TestCase
{
    /** Files of src/ born in 2.17.0 by forward 066. */
    public const NEW_FILES = [
        'Cache/CachedRuleStateCatalog',
        'Cache/MemoizedCatalogVersion',
        'Contracts/Engine/IDescribedDocumentRuleDefinition',
        'Contracts/Engine/IRuleStateCatalog',
        'Engine/RuleRestriction',
        'Engine/RuleState',
        'Engine/RuleStateKind',
    ];

    /** Files of src/ changed in 2.17.0 by forward 066: `@version 2.17.0`, and their docblock says what changed. */
    public const CHANGED_FILES = [
        'Cache/CachedRuleCatalog',
        'Cache/CachedRuleTypeCatalog',
        'Engine/DocumentRuleDefinition',
        'Engine/InMemoryRuleCatalog',
        'Engine/PdoRuleCatalog',
        'Engine/RulePrecedence',
    ];

    /** The concrete catalogs of the library that implement IRuleStateCatalog: each one is in the pool of the property. */
    private const POOL = [InMemoryRuleCatalog::class, PdoRuleCatalog::class, CachedRuleStateCatalog::class, CachedRuleStateDocumentMatrixCatalog::class];

    /** Seeds of the property (D7): fixed. */
    private const SEEDS = [20261201, 20261202, 20261203];

    private const RULES_PER_SEED = 60;

    private const DDL = __DIR__ . '/../../resources/sql/rule_catalog.ansi.sql';

    /** The columns of the rule table PdoRuleCatalog reads without an optional mapping (2.12.0 to 2.16.0). */
    private const COLUMNS = 'code, name, description, rule_type, violation_action, int_value, decimal_value, text_value, legal_basis, violation_message, condition_expression, priority, scope, scenario, parameters, active, product_code, plan_code, valid_from, valid_until';

    /** The page of each example. */
    private const EXAMPLES = ['22.4' => 'rule-engine/real-consumer.md', '23.2' => 'caching/index.md'];

    private int $now = 7_000_000;

    /** @var array<class-string, true> Classes of the pool that answered a query of the property */
    private array $exercised = [];

    /** @var array<string, array<string, int>> store => kind (and `window`: Missing decided by rule 2; `2.17`: queries the oracle of 2.17.0 answers otherwise) => count, over every seed */
    public array $totals = [];

    public function run(): void
    {
        $this->testRestrictionOf();
        $this->testRuleStateValue();
        $this->testDecisionCaseByCase();
        $this->testWithoutTheCapability();
        $this->testInMemoryWithInactive();
        $this->testDescribedDocument();
        $this->testMemoizedCatalogVersion();
        $this->testExamplesAreTheSameInBothLanguages();
        $withCache = interface_exists(CacheInterface::class);
        if ($withCache) {
            $this->testTheCacheKeepsTheCapability();
            $this->testTheCacheKeepsTheDescription();
            $this->testMemoizedVersionThroughTheCache();
        }
        foreach (self::SEEDS as $seed) {
            $this->property($seed, null, 'memória');
        }
        fwrite(STDOUT, '    [066] propriedade em memória (sementes ' . implode(', ', self::SEEDS) . '): ' . json_encode($this->totals['memória'], JSON_UNESCAPED_UNICODE) . "\n");
        $this->assertTrue(($this->totals['memória']['2.17 inactive→missing'] ?? 0) > 0 && ($this->totals['memória']['2.17 missing→inactive'] ?? 0) > 0, 'controle negativo (068): a propriedade alcança os dois casos em que o oráculo de 2.17.0 reprova a implementação');

        if (!extension_loaded('pdo_sqlite')) {
            fwrite(STDOUT, "    [AVISO] pdo_sqlite ausente; o Módulo 51 roda só a parte em memória.\n");
            $this->testCoverageGuard(false);

            return;
        }
        $this->testSqlOfTheActiveReadsIsThatOf2_16();
        $this->testSqlOfTheStateRead();
        $this->testPdoDescription(self::sqlite(), 'SQLite');
        foreach (self::SEEDS as $seed) {
            $this->property($seed, self::sqlite(), 'SQLite');
        }
        $this->testExample224();
        if ($withCache) {
            $this->testExample232();
        }

        foreach (['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $family => $label) {
            $pdo = self::connectFromEnvironment($family);
            if ($pdo === null) {
                fwrite(STDOUT, '    [AVISO] ASPEC_PDO_' . strtoupper($family) . "_DSN não definido; Módulo 51 em {$label} pulado.\n");
                continue;
            }
            $before = $this->getAssertionCount();
            self::resetSchema($pdo);
            $this->testPdoDescription($pdo, $label);
            self::resetSchema($pdo);
            $this->property(self::SEEDS[0], $pdo, $label);
            self::dropSchema($pdo);
            fwrite(STDOUT, "    [066] {$label} " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ': estado da regra, descrição do grupo e propriedade OK (' . ($this->getAssertionCount() - $before) . " asserções)\n");
        }

        $this->testCoverageGuard(true);
    }

    // =====================================================================
    // D4: the level of a rule
    // =====================================================================

    private function testRestrictionOf(): void
    {
        $rule = static fn(array $parameters): RuleDefinition => new RuleDefinition('r', 'r', 't', parameters: $parameters);
        $this->assertEquals(RuleRestriction::Plan, RulePrecedence::restrictionOf($rule(['product_code' => 'P', 'plan_code' => 'L'])), 'D4: plano');
        $this->assertEquals(RuleRestriction::Plan, RulePrecedence::restrictionOf($rule(['plan_code' => 'L'])), 'D4: plano sem produto');
        $this->assertEquals(RuleRestriction::Plan, RulePrecedence::restrictionOf($rule(['plan_code' => 0])), 'D4: plano 0 é restrição');
        $this->assertEquals(RuleRestriction::Product, RulePrecedence::restrictionOf($rule(['product_code' => 'P'])), 'D4: produto');
        $this->assertEquals(RuleRestriction::Product, RulePrecedence::restrictionOf($rule(['product_code' => 'P', 'plan_code' => ''])), "D4: plano '' = sem plano");
        $this->assertEquals(RuleRestriction::Product, RulePrecedence::restrictionOf($rule(['product_code' => '0', 'plan_code' => null])), "D4: produto '0' é restrição");
        $this->assertEquals(RuleRestriction::None, RulePrecedence::restrictionOf($rule([])), 'D4: nenhuma');
        $this->assertEquals(RuleRestriction::None, RulePrecedence::restrictionOf($rule(['product_code' => '', 'other' => 'x'])), "D4: produto '' = nenhuma");
        $this->assertEquals(['plan', 'product', 'none'], array_map(static fn(RuleRestriction $r): string => $r->value, RuleRestriction::cases()), 'D4: os três níveis');
        $this->assertEquals(['active', 'inactive', 'missing'], array_map(static fn(RuleStateKind $k): string => $k->value, RuleStateKind::cases()), 'D2: os três estados');

        // The precedence did not change: plan > product > none, then priority, then code
        $a = new RuleDefinition('a', 'a', 't', priority: 9, scope: 's', parameters: ['product_code' => 'P']);
        $b = new RuleDefinition('b', 'b', 't', priority: 0, scope: 's', parameters: ['product_code' => 'P', 'plan_code' => 'L']);
        $c = new RuleDefinition('c', 'c', 't', priority: 9, scope: 's');
        $this->assertTrue(RulePrecedence::compare($b, $a) < 0 && RulePrecedence::compare($a, $c) < 0 && RulePrecedence::compare($b, $c) < 0, 'D4: a ordem da precedência inalterada');
        $this->assertTrue(RulePrecedence::compare($a, $b) > 0 && RulePrecedence::compare($c, $a) > 0, 'D4: antissimétrica');
        $this->assertEquals(0, RulePrecedence::compare($a, $a), 'D4: reflexiva');
    }

    // =====================================================================
    // D2: the value
    // =====================================================================

    private function testRuleStateValue(): void
    {
        $on = new RuleDefinition('on', 'on', 't');
        $off = new RuleDefinition('off', 'off', 't', active: false);
        $off2 = new RuleDefinition('off2', 'off2', 't', active: false);

        $active = new RuleState(RuleStateKind::Active, $on);
        $this->assertTrue($active->rule === $on && $active->inactive === [], 'RuleState: a regra, sem desligadas');
        $this->assertTrue($active->isActive() && !$active->isInactive() && !$active->isMissing(), 'RuleState: ativa');
        $this->assertEquals([$off, $off2], (new RuleState(RuleStateKind::Inactive, null, ['x' => $off, 'y' => $off2]))->inactive, 'RuleState: as desligadas, em lista');
        $inactive = new RuleState(RuleStateKind::Inactive, null, [$off]);
        $this->assertTrue(!$inactive->isActive() && $inactive->isInactive() && !$inactive->isMissing() && $inactive->rule === null, 'RuleState: desligada');
        $missing = new RuleState(RuleStateKind::Missing);
        $this->assertTrue(!$missing->isActive() && !$missing->isInactive() && $missing->isMissing() && $missing->inactive === [], 'RuleState: ausente');
        $this->assertEquals([$off], (new RuleState(RuleStateKind::Missing, null, [$off]))->inactive, 'RuleState: ausente com desligada (ligada fora da vigência)');

        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Active), 'ativa sem regra');
        $this->assertEquals('A rule state active needs a rule.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Missing, $on), 'ausente com regra');
        $this->assertEquals('A rule state missing cannot carry a rule.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Inactive, $on, [$off]), 'desligada com regra');
        $this->assertEquals('A rule state inactive cannot carry a rule.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Active, $off), 'ativa com regra desligada');
        $this->assertEquals('The rule of an active state must be active, rule "off" is not.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Active, $on, [$off]), 'ativa com desligadas');
        $this->assertEquals('A rule state active carries no inactive candidate: they are looked for only when no rule applies.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Missing, null, [$off, $on]), 'ligada entre as desligadas');
        $this->assertEquals('The inactive candidates of a rule state must be inactive rules, active rule "on" given.', $e->getMessage());
        $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Active, $on, ['off']), 'ativa com algo que não é regra');
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Missing, null, ['off']), 'não é regra');
        $this->assertEquals('The inactive candidates of a rule state must be inactive rules, string given.', $e->getMessage());
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new RuleState(RuleStateKind::Inactive), 'desligada sem candidata');
        $this->assertEquals('A rule state inactive needs at least one inactive candidate.', $e->getMessage());
        $this->assertTrue((new \ReflectionClass(RuleState::class))->isFinal() && (new \ReflectionClass(RuleState::class))->isReadOnly(), 'RuleState: final e imutável');
    }

    // =====================================================================
    // D2: the decision, case by case
    // =====================================================================

    private function testDecisionCaseByCase(): void
    {
        $r = static fn(string $code, bool $active = true, ?string $scenario = null, array $parameters = [], int $priority = 0, ?string $scope = 's', string $type = 't'): RuleDefinition => new RuleDefinition(
            code: $code,
            name: $code,
            ruleType: $type,
            priority: $priority,
            scope: $scope,
            scenario: $scenario,
            parameters: $parameters,
            active: $active
        );
        $state = static function (array $rules, ?string $scenario = null, array $filters = []): array {
            $catalog = new InMemoryRuleCatalog($rules);
            $s = RulePrecedence::findRuleState($catalog, 's', 't', $scenario, $filters);
            $rule = RulePrecedence::findRule($catalog, 's', 't', $scenario, $filters);

            return [$s->kind->value, $s->rule?->getCode(), array_map(static fn(IRuleDefinition $x): string => $x->getCode(), $s->inactive), $s->rule === $rule];
        };
        $gold = ['product_code' => 'P', 'plan_code' => 'L'];

        $this->assertEquals(['active', 'G', [], true], $state([$r('G'), $r('PL', false, null, $gold)], null, $gold), 'D2: desligar a específica não anula a genérica ligada (e Active não procura as desligadas)');
        $this->assertEquals(['active', 'PL', [], true], $state([$r('G'), $r('PL', true, null, $gold)], null, $gold), 'D2 (1): a mais específica, a de findRule()');
        $this->assertEquals(['inactive', null, ['G'], true], $state([$r('G', false)]), 'D2 (3): só desligada');
        $this->assertEquals(['missing', null, [], true], $state([]), 'D2 (4): nada');
        $this->assertEquals(['missing', null, [], true], $state([$r('O', false, null, [], 0, 's', 'u')]), 'D2: desligada de outro tipo não conta');
        $window = ['valid_from' => '2026-01-01', 'valid_until' => '2026-06-30'];
        $this->assertEquals(['missing', null, ['G'], true], $state([$r('A', true, null, $window), $r('G', false)], null, ['reference_date' => '2026-07-01']), 'D2 (2): ligada fora da vigência é falta, mesmo com desligada');
        $this->assertEquals(['active', 'A', [], true], $state([$r('A', true, null, $window), $r('G', false)], null, ['reference_date' => '2026-06-30']), 'D2: dentro da vigência (inclusiva)');
        $this->assertEquals(['active', 'A', [], true], $state([$r('A', true, null, $window)], null, []), 'D2: sem reference_date a vigência não é avaliada');
        $this->assertEquals(['missing', null, [], true], $state([$r('G', false, null, $window)], null, ['reference_date' => '2025-12-31']), 'D2: desligada fora da própria vigência não conta');
        $this->assertEquals(['inactive', null, ['G'], true], $state([$r('G', false, null, $window)], null, ['reference_date' => '2026-01-01']), 'D2: desligada dentro da vigência');
        $this->assertEquals(['missing', null, [], true], $state([$r('X', false, 'x')]), 'D2: desligada de cenário, pedido sem cenário');
        $this->assertEquals(['inactive', null, ['X'], true], $state([$r('X', false, 'x')], 'x'), 'D2: desligada do cenário pedido');
        $this->assertEquals(['missing', null, [], true], $state([$r('Y', false, 'y')], 'x'), 'D2: desligada de outro cenário');
        $this->assertEquals(['missing', null, [], true], $state([$r('Y', true, 'y')], 'x'), 'D2: ligada de outro cenário não é falta por vigência');
        $this->assertEquals(['inactive', null, ['G'], true], $state([$r('G', false, '')], ''), "D2: cenário '' = sem cenário");
        $this->assertEquals(['missing', null, [], true], $state([$r('O', false, null, [], 0, 'other')]), 'D2: desligada de outro escopo');
        $this->assertEquals(['inactive', null, ['E', 'N'], true], $state([$r('N', false, null, [], 0, null), $r('E', false, null, [], 0, '')]), 'D2: desligada global (escopo nulo ou vazio) conta');
        $this->assertEquals(['missing', null, [], true], $state([$r('P2', false, null, ['product_code' => 'P2'])], null, ['product_code' => 'P1']), 'D2: restrição de produto não satisfeita');
        $this->assertEquals(['inactive', null, ['G'], true], $state([$r('PL', true, null, $gold), $r('G', false)], null, ['product_code' => 'P']), 'D2: ligada de plano sem o plano no filtro não é candidata');
        $this->assertEquals(['inactive', null, ['G'], true], $state([$r('PL', true, null, $gold + $window), $r('G', false)], null, $gold + ['reference_date' => '2027-01-01']), 'D1 (068): ligada de plano fora da vigência não decide; a genérica desligada decide (2.17.0: Missing)');
        $this->assertEquals(
            ['inactive', null, ['X-PL', 'X-P', 'X-0b', 'X-0c', 'G-PL', 'G-9', 'G-a'], true],
            $state([$r('G-a', false), $r('G-9', false, null, [], 9), $r('G-PL', false, null, $gold), $r('X-0c', false, 'x'), $r('X-0b', false, 'x'), $r('X-P', false, 'x', ['product_code' => 'P']), $r('X-PL', false, 'x', $gold)], 'x', $gold),
            'D2: as desligadas na ordem da precedência (cenário, plano > produto > nada, prioridade, code)'
        );
        $this->assertEquals(['active', 'G', [], true], $state([$r('G')], null, ['rent' => 9, 'product' => 'X']), 'D2: as outras chaves do contexto são ignoradas');

        // Forward 068, D1: the generic rule decides. The two cases that changed (§1.2 of the forward), the specific rule
        // switched off under the generic one of the scenario that is on, the cases around them, and the negative control:
        // the oracle of 2.17.0 rejects the implementation in the two cases that changed, and agrees in the others.
        $row = static fn(string $code, string $active, ?string $scenario = null, ?string $product = null, ?string $plan = null, ?string $from = null, ?string $until = null): array => [
            'code' => $code, 'name' => $code, 'rule_type' => 't', 'scope' => 's', 'scenario' => $scenario, 'product_code' => $product,
            'plan_code' => $plan, 'priority' => 0, 'valid_from' => $from, 'valid_until' => $until, 'active' => $active,
        ];
        $july = ['reference_date' => '2026-07-01'];
        $named = [
            'específica (plano) desligada, sem genérica: Missing (2.17.0: Inactive)' => [[$row('PL', 'N', null, 'P', 'L')], null, $gold, ['missing', null, ['PL']], true],
            'específica (produto) desligada, sem genérica: Missing (2.17.0: Inactive)' => [[$row('PR', 'N', null, 'P')], null, ['product_code' => 'P'], ['missing', null, ['PR']], true],
            'específica do cenário desligada, sem genérica: Missing (2.17.0: Inactive)' => [[$row('X-PL', 'N', 'x', 'P', 'L')], 'x', $gold, ['missing', null, ['X-PL']], true],
            'específica ligada fora da vigência, genérica desligada: Inactive (2.17.0: Missing)' => [[$row('PL', 'Y', null, 'P', 'L', '2026-01-01', '2026-06-30'), $row('G', 'N')], null, $gold + $july, ['inactive', null, ['G']], true],
            'específica do cenário ligada fora da vigência, genérica do cenário desligada: Inactive (2.17.0: Missing)' => [[$row('X-P', 'Y', 'x', 'P', null, null, '2026-06-30'), $row('X', 'N', 'x')], 'x', ['product_code' => 'P'] + $july, ['inactive', null, ['X']], true],
            'específica desligada, genérica do cenário ligada: Active' => [[$row('X-PL', 'N', 'x', 'P', 'L'), $row('X', 'Y', 'x')], 'x', $gold, ['active', 'X', []], false],
            'específica desligada, genérica global ligada, pedido com cenário: Active' => [[$row('X-PL', 'N', 'x', 'P', 'L'), $row('G', 'Y')], 'x', $gold, ['active', 'G', []], false],
            'específica e genérica do cenário desligadas: Inactive, as duas listadas' => [[$row('X-PL', 'N', 'x', 'P', 'L'), $row('X', 'N', 'x')], 'x', $gold, ['inactive', null, ['X-PL', 'X']], false],
            'genérica do cenário ligada fora da vigência, específica desligada: Missing' => [[$row('X', 'Y', 'x', null, null, '2026-01-01', '2026-06-30'), $row('X-P', 'N', 'x', 'P')], 'x', ['product_code' => 'P'] + $july, ['missing', null, ['X-P']], false],
            'genérica ligada fora da vigência, genérica do cenário desligada: Missing' => [[$row('G', 'Y', null, null, null, null, '2026-06-30'), $row('X', 'N', 'x')], 'x', $july, ['missing', null, ['X']], false],
            'específica ligada fora da vigência e nada mais: Missing' => [[$row('PL', 'Y', null, 'P', 'L', '2026-01-01', '2026-06-30')], null, $gold + $july, ['missing', null, []], false],
            "produto '' é genérica" => [[$row('G', 'N', null, '')], null, [], ['inactive', null, ['G']], false],
        ];
        foreach ($named as $name => [$rows, $scenario, $filters, $expected, $changed]) {
            $catalog = new InMemoryRuleCatalog(array_map(static fn(array $x): RuleDefinition => RuleDefinition::fromArray($x), $rows));
            $s = RulePrecedence::findRuleState($catalog, 's', 't', $scenario, $filters);
            $got = [$s->kind->value, $s->rule?->getCode(), array_map(static fn(IRuleDefinition $x): string => $x->getCode(), $s->inactive)];
            $this->assertEquals($expected, $got, "D1 (068): {$name}");
            $days = isset($filters['reference_date']) ? [$filters['reference_date']] : [];
            $this->assertEquals($expected, self::oracle($rows, 's', 't', $scenario, $filters['product_code'] ?? null, $filters['plan_code'] ?? null, $days), "D1 (068): o oráculo, {$name}");
            $before = self::oracleOf2_17($rows, 's', 't', $scenario, $filters['product_code'] ?? null, $filters['plan_code'] ?? null, $days);
            if ($changed) {
                $this->assertTrue($before[0] !== $got[0] && $before[2] === $got[2], "controle negativo (068): o oráculo de 2.17.0 reprova a implementação ({$name}: {$before[0]} × {$got[0]}), com as mesmas desligadas");
            } else {
                $this->assertEquals($before, $got, "D1 (068): o caso não mudou ({$name})");
            }
        }

        // Decision of the coordinator: on Active the catalog is read once, the state read is not made
        $spy = self::countingStateCatalog(new InMemoryRuleCatalog([$r('G'), $r('PL', false, null, $gold), $r('O', false, null, [], 0, 's', 'u')]));
        $this->assertTrue(RulePrecedence::findRuleState($spy, 's', 't', null, $gold)->isActive(), 'D2: Active pelo espião');
        $this->assertEquals(['t' => 1], $spy->reads, 'D2: Active lê o catálogo uma vez, sem findRulesByTypeWithInactive()');
        $this->assertTrue(RulePrecedence::findRuleState($spy, 's', 'u', null, $gold)->isInactive(), 'D2: Inactive pelo espião');
        $this->assertEquals(['t' => 2, 'x' => 1], $spy->reads, 'D2: sem regra ativa, a segunda leitura');
        $this->assertTrue(RulePrecedence::findRuleState($spy, 's', 'none')->isMissing(), 'D2: Missing pelo espião');
        $this->assertEquals(['t' => 3, 'x' => 2], $spy->reads, 'D2: Missing também lê as desligadas');

        $this->assertThrows(LegacyVocabularyException::class, fn() => RulePrecedence::findRuleState(new InMemoryRuleCatalog([$r('G')]), 's', 't', null, ['codigo_produto' => 'P']), 'D2: chave legada recusada');
        $this->assertThrows(InvalidArgumentException::class, fn() => RulePrecedence::findRuleState(new InMemoryRuleCatalog([]), 's', 't', null, ['reference_date' => 'not a date']), 'D2: data inválida recusada, mesmo sem regra');
    }

    private function testWithoutTheCapability(): void
    {
        $inner = new InMemoryRuleCatalog([new RuleDefinition('g', 'g', 't', scope: 's')]);
        $typeOnly = new CountingRuleCatalog($inner);
        $e = $this->assertThrows(LogicException::class, fn() => RulePrecedence::findRuleState($typeOnly, 's', 't'), 'D2: catálogo só com IRuleTypeCatalog');
        $this->assertEquals(
            'RulePrecedence::findRuleState() needs a catalog implementing ' . IRuleStateCatalog::class . ' (the rules of a type with the inactive ones), '
            . CountingRuleCatalog::class . ' given: InMemoryRuleCatalog, PdoRuleCatalog and CachedRuleCatalog::decorate() over them implement it.',
            $e->getMessage(),
            'D2: a mensagem diz qual capacidade falta'
        );
        $this->assertEquals(0, $typeOnly->total(), 'D2: recusado antes de qualquer leitura (nunca responde Missing sem saber)');
        $plain = self::plainCatalog($inner);
        $this->assertThrows(LogicException::class, fn() => RulePrecedence::findRuleState($plain, 's', 't'), 'D2: catálogo sem capacidade nenhuma');
        $this->assertEquals('g', RulePrecedence::findRule($plain, 's', 't')?->getCode(), 'findRule() continua sobre qualquer catálogo');
        $this->assertFalse(is_subclass_of(IRuleStateCatalog::class, IRuleCatalog::class), 'D1: IRuleStateCatalog não estende IRuleCatalog');
        $this->assertTrue(is_subclass_of(IRuleStateCatalog::class, IRuleTypeCatalog::class), 'D1: IRuleStateCatalog estende IRuleTypeCatalog');
        $this->assertEquals(['findRulesByTypeWithInactive', 'findRulesByType'], array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(IRuleStateCatalog::class))->getMethods()), 'D1: um método novo');
        foreach ([IRuleCatalog::class => 3, IRuleTypeCatalog::class => 1, IDocumentRuleDefinition::class => 9, ICatalogVersion::class => 1, IRuleDefinition::class => count((new \ReflectionClass(IRuleDefinition::class))->getMethods())] as $published => $methods) {
            $this->assertCount($methods, (new \ReflectionClass($published))->getMethods(), "{$published}: nenhum método novo");
        }
        $this->assertFalse(method_exists(IRuleDefinition::class, 'getGroupDescription') || method_exists(IDocumentRuleDefinition::class, 'getGroupDescription'), 'D5: a interface publicada não ganha método');
    }

    // =====================================================================
    // D1: the read in memory
    // =====================================================================

    private function testInMemoryWithInactive(): void
    {
        $catalog = new InMemoryRuleCatalog([
            new RuleDefinition('b', 'b', 't', priority: 1, scope: 's', active: false),
            new RuleDefinition('a', 'a', 't', priority: 1, scope: 's', scenario: 'x'),
            new RuleDefinition('c', 'c', 't', priority: 5, scope: null, active: false, parameters: ['valid_until' => '2026-01-31']),
            new RuleDefinition('d', 'd', 'u', priority: 9, scope: 's', active: false),
            new RuleDefinition('e', 'e', 't', priority: 9, scope: 'other', active: false),
            new RuleDefinition('f', 'f', 't', priority: 7, scope: 's', parameters: ['valid_until' => '2026-01-31']),
            new RuleDefinition('g', 'g', 't', priority: 9, scope: 's', active: false, parameters: ['product_code' => 'P']),
        ]);
        $codes = static fn(array $rules): array => array_map(static fn(IRuleDefinition $rule): string => $rule->getCode() . ($rule->isActive() ? '' : '-'), $rules);
        $this->assertEquals(['f', 'c-', 'a', 'b-'], $codes($catalog->findRulesByTypeWithInactive('s', 't')), 'D1: ativas e desligadas, todos os cenários, prioridade e code');
        $this->assertEquals(['g-', 'f', 'c-', 'a', 'b-'], $codes($catalog->findRulesByTypeWithInactive('s', 't', ['product_code' => 'P'])), 'D1: restrição de produto');
        $this->assertEquals(['f', 'a', 'b-'], $codes($catalog->findRulesByTypeWithInactive('s', 't', ['reference_date' => new DateTimeImmutable('2026-02-01')])), 'D1: a vigência recorta só as desligadas');
        $this->assertEquals(['a'], $codes($catalog->findRulesByType('s', 't', ['reference_date' => '2026-02-01'])), 'D1: findRulesByType() intacto');
        $this->assertEquals([], $catalog->findRulesByTypeWithInactive('s', 'none'));
        $this->assertThrows(LegacyVocabularyException::class, fn() => $catalog->findRulesByTypeWithInactive('s', 't', ['data_referencia' => '2026-01-01']), 'D1: chave legada recusada');
        $this->assertThrows(InvalidArgumentException::class, fn() => (new InMemoryRuleCatalog())->findRulesByTypeWithInactive('s', 't', ['reference_date' => 'not a date']), 'D1: data inválida recusada sem regra');
        $this->assertThrows(InvalidArgumentException::class, fn() => (new InMemoryRuleCatalog())->findRulesByTypeWithInactive('s', 't', ['reference_date' => 20260101]), 'D1: data que não é texto');
        $this->assertEquals([], (new InMemoryRuleCatalog())->findRulesByTypeWithInactive('s', 't', ['reference_date' => null]), 'D1: reference_date nulo = sem data');
        $this->assertThrows(LegacyVocabularyException::class, fn() => (new InMemoryRuleCatalog([new RuleDefinition('p', 'p', 't', scope: 's', active: false, parameters: ['codigo_produto' => 'P'])]))->findRulesByTypeWithInactive('s', 't'), 'D1: restrição legada nos parâmetros recusada');
    }

    // =====================================================================
    // D5: the description of the group
    // =====================================================================

    private function testDescribedDocument(): void
    {
        $plain = new DocumentRuleDefinition('g', 'doc', 's');
        $this->assertTrue($plain instanceof IDescribedDocumentRuleDefinition && $plain->getGroupDescription() === null, 'D5: sem descrição = null');
        $described = new DocumentRuleDefinition('g', 'doc', 's', groupDescription: 'Proof of income');
        $this->assertEquals('Proof of income', $described->getGroupDescription(), 'D5: a descrição');
        $this->assertEquals('Proof of income', DocumentRuleDefinition::fromArray(['group_code' => 'g', 'document_type_code' => 'doc', 'scope' => 's', 'group_description' => 'Proof of income'])->getGroupDescription(), 'D5: fromArray()');
        $this->assertEquals('12', DocumentRuleDefinition::fromArray(['group_code' => 'g', 'document_type_code' => 'doc', 'scope' => 's', 'group_description' => 12])->getGroupDescription(), 'D5: como texto');
        $this->assertTrue(DocumentRuleDefinition::fromArray(['group_code' => 'g', 'document_type_code' => 'doc', 'scope' => 's', 'group_description' => ''])->getGroupDescription() === null, "D5: '' = null");
        $this->assertTrue(DocumentRuleDefinition::fromArray(['group_code' => 'g', 'document_type_code' => 'doc', 'scope' => 's', 'group_description' => null])->getGroupDescription() === null, 'D5: NULL = null');
        $this->assertTrue(DocumentRuleDefinition::fromArray(['group_code' => 'g', 'document_type_code' => 'doc', 'scope' => 's'])->getGroupDescription() === null, 'D5: sem a chave = null');
        $this->assertTrue($plain == DocumentRuleDefinition::fromArray(['group_code' => 'g', 'document_type_code' => 'doc', 'scope' => 's']), 'D5: igualdade de 2.16.0 sem descrição');
        $this->assertFalse(in_array('getGroupDescription', get_class_methods(IDocumentRuleDefinition::class), true), 'D5: IDocumentRuleDefinition inalterada');
        $this->assertTrue(is_subclass_of(IDescribedDocumentRuleDefinition::class, IDocumentRuleDefinition::class), 'D5: interface filha');
        $engine = (new InMemoryRuleCatalog([], [$described]))->findDocumentRules('s');
        $this->assertTrue($engine[0] === $described, 'D5: o catálogo em memória devolve a exigência como está');
    }

    // =====================================================================
    // D6: the memoized version
    // =====================================================================

    private function testMemoizedCatalogVersion(): void
    {
        $inner = self::scriptedVersion();
        $time = 100.0;
        $clockCalls = 0;
        $clock = static function () use (&$time, &$clockCalls): float {
            $clockCalls++;

            return $time;
        };
        $this->assertThrows(InvalidArgumentException::class, fn() => new MemoizedCatalogVersion($inner, -1), 'D6: janela negativa');
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new MemoizedCatalogVersion($inner, -5));
        $this->assertEquals('The window of a memoized catalog version must be at least 0 seconds, -5 given.', $e->getMessage());

        $always = new MemoizedCatalogVersion($inner, 0, $clock);
        $inner->values = ['v1', 'v2', 'v3'];
        $this->assertEquals(['v1', 'v2', 'v3'], [$always->catalogVersion(), $always->catalogVersion(), $always->catalogVersion()], 'D6: 0 = lê sempre');
        $this->assertEquals([3, 0], [$inner->reads, $clockCalls], 'D6: 0 nunca consulta o relógio');
        $this->assertTrue($always->getInner() === $inner && $always->getSeconds() === 0, 'D6: getters');

        $inner->reads = 0;
        $inner->values = ['v1', 'v2', 'v3', 'v4', 'v5'];
        $memo = new MemoizedCatalogVersion($inner, 5, $clock);
        $this->assertEquals('v1', $memo->catalogVersion(), 'D6: primeira leitura');
        $time = 104.999;
        $this->assertEquals(['v1', 1], [$memo->catalogVersion(), $inner->reads], 'D6: dentro da janela');
        $time = 105.0;
        $this->assertEquals(['v2', 2], [$memo->catalogVersion(), $inner->reads], 'D6: a janela vence em N segundos exatos');
        $time = 106.0;
        $this->assertEquals(['v2', 2], [$memo->catalogVersion(), $inner->reads], 'D6: a janela conta da última leitura');
        $memo->forget();
        $this->assertEquals(['v3', 3], [$memo->catalogVersion(), $inner->reads], 'D6: forget()');
        $time = 105.5;
        $this->assertEquals(['v4', 4], [$memo->catalogVersion(), $inner->reads], 'D6: relógio que volta encerra a janela');
        $time = 105.6;
        $this->assertEquals(['v4', 4], [$memo->catalogVersion(), $inner->reads], 'D6: e abre outra');

        // A failure is never memoized
        $time = 200.0;
        $inner->failures = 1;
        $e = $this->assertThrows(RuntimeException::class, fn() => $memo->catalogVersion(), 'D6: a falha sobe');
        $this->assertEquals('version unreadable', $e->getMessage());
        $this->assertEquals(['v5', 6], [$memo->catalogVersion(), $inner->reads], 'D6: a seguinte tenta de novo, no mesmo instante');
        $time = 210.0;
        $inner->values = ['v6'];
        $inner->failures = 2;
        $this->assertThrows(RuntimeException::class, fn() => $memo->catalogVersion(), 'D6: falha depois da janela, sem devolver o valor vencido');
        $this->assertThrows(RuntimeException::class, fn() => $memo->catalogVersion(), 'D6: e de novo (nada memorizado)');
        $this->assertEquals(['v6', 9], [$memo->catalogVersion(), $inner->reads], 'D6: volta a ler');

        $fresh = self::scriptedVersion();
        $fresh->failures = 1;
        $first = new MemoizedCatalogVersion($fresh, 60, $clock);
        $this->assertThrows(RuntimeException::class, fn() => $first->catalogVersion(), 'D6: a primeira leitura falha');
        $fresh->values = ['w1'];
        $this->assertEquals('w1', $first->catalogVersion(), 'D6: nada memorizado depois da falha');

        $real = self::scriptedVersion();
        $real->values = ['r1', 'r2'];
        $default = new MemoizedCatalogVersion($real, 30);
        $this->assertEquals(['r1', 'r1', 1], [$default->catalogVersion(), $default->catalogVersion(), $real->reads], 'D6: relógio padrão (microtime)');
        $this->assertTrue((new \ReflectionClass(MemoizedCatalogVersion::class))->implementsInterface(ICatalogVersion::class), 'D6: é um ICatalogVersion');
        $this->assertEquals(7, (new \ReflectionMethod(CachedRuleCatalog::class, 'decorate'))->getNumberOfParameters(), 'D6: a assinatura de decorate() não muda');
    }

    private function testMemoizedVersionThroughTheCache(): void
    {
        $inner = self::scriptedVersion();
        $inner->values = array_fill(0, 20, 'v1');
        $time = 0;
        $memo = new MemoizedCatalogVersion($inner, 5, static function () use (&$time): int {
            return $time;
        });
        $reads = new CountingRuleCatalog(new InMemoryRuleCatalog([new RuleDefinition('g', 'g', 't', intValue: 30, scope: 's'), new RuleDefinition('x', 'x', 't', intValue: 45, scope: 's', scenario: 'x')]));
        $errors = new InMemoryFeatureFlagErrorReporter();
        $catalog = CachedRuleCatalog::decorate($reads, new ArrayCache(fn(): int => $this->now), 60, $memo, reporter: $errors);
        for ($i = 0; $i < 10; $i++) {
            RulePrecedence::findRule($catalog, 's', 't', $i % 2 === 0 ? 'x' : null);
        }
        $this->assertEquals([1, 1], [$inner->reads, $reads->total()], 'D6: dez leituras, uma versão lida e uma ida ao catálogo');
        $inner->values = ['v2', 'v2'];
        $time = 4;
        RulePrecedence::findRule($catalog, 's', 't', 'x');
        $this->assertEquals([1, 1], [$inner->reads, $reads->total()], 'D6: dentro da janela a versão nova não é vista');
        $time = 5;
        RulePrecedence::findRule($catalog, 's', 't', 'x');
        $this->assertEquals([2, 2], [$inner->reads, $reads->total()], 'D6: vencida, a versão nova (outra chave) e o catálogo de novo');
        $time = 10;
        $inner->failures = 1;
        $this->assertEquals(45, RulePrecedence::findRule($catalog, 's', 't', 'x')?->getIntValue(), 'D6: versão que falha manda a leitura ao catálogo');
        $this->assertEquals([3, 3, 1], [$inner->reads, $reads->total(), count($errors->entries())], 'D6: reportada, não memorizada');
        RulePrecedence::findRule($catalog, 's', 't', 'x');
        $this->assertEquals([4, 3], [$inner->reads, $reads->total()], 'D6: a seguinte lê a versão de novo e acerta o cache');
    }

    // =====================================================================
    // D3: the cache
    // =====================================================================

    private function testTheCacheKeepsTheCapability(): void
    {
        $cache = new ArrayCache(fn(): int => $this->now);
        $memory = new InMemoryRuleCatalog([
            new RuleDefinition('g', 'g', 't', scope: 's', active: false),
            new RuleDefinition('x', 'x', 't', intValue: 7, scope: 's', scenario: 'x', parameters: ['valid_until' => '2026-01-01']),
        ]);
        $decorated = CachedRuleCatalog::decorate($memory, $cache);
        $this->assertEquals(CachedRuleStateDocumentMatrixCatalog::class, $decorated::class, 'D3: decorate() escolhe o decorador com o estado (e, desde 2.18.0, forward 068, com o estado da matriz)');
        $this->assertTrue($decorated instanceof CachedRuleStateCatalog && $decorated instanceof CachedRuleTypeCatalog && $decorated instanceof IRuleStateCatalog && $decorated->getInner() === $memory, 'D3: ainda um CachedRuleStateCatalog e um CachedRuleTypeCatalog');
        $this->assertEquals(CachedRuleTypeCatalog::class, CachedRuleCatalog::decorate(new CountingRuleCatalog($memory), $cache)::class, 'D3: só IRuleTypeCatalog = CachedRuleTypeCatalog');
        $this->assertEquals(CachedRuleCatalog::class, CachedRuleCatalog::decorate(self::plainCatalog($memory), $cache)::class, 'D3: sem capacidade = CachedRuleCatalog');
        $this->assertFalse((new \ReflectionClass(CachedRuleTypeCatalog::class))->isFinal(), 'D3: CachedRuleTypeCatalog deixou de ser final');
        $this->assertTrue(!(new \ReflectionClass(CachedRuleStateCatalog::class))->isFinal() && (new \ReflectionClass(CachedRuleStateDocumentMatrixCatalog::class))->isFinal(), 'D3: CachedRuleStateCatalog deixou de ser final em 2.18.0 (forward 068); a subclasse com a matriz é final');

        $counting = self::countingStateCatalog($memory);
        $catalog = CachedRuleCatalog::decorate($counting, $cache, catalogId: 'state');
        $this->assertTrue($catalog instanceof IRuleStateCatalog, 'D3: a capacidade não some');
        $miss = $catalog->findRulesByTypeWithInactive('s', 't');
        $hit = $catalog->findRulesByTypeWithInactive('s', 't');
        $this->assertEquals(['x' => 1], $counting->reads, 'D3: uma leitura por chave');
        $this->assertTrue($miss == $hit && $hit == $memory->findRulesByTypeWithInactive('s', 't'), 'D3: o acerto é a mesma resposta');
        $this->assertEquals(['g', false, 'x', true], [$hit[0]->getCode(), $hit[0]->isActive(), $hit[1]->getCode(), $hit[1]->isActive()], 'D3: o estado de cada regra volta do cache');
        $typed = $catalog->findRulesByType('s', 't');
        $this->assertEquals(['x' => 1, 't' => 1], $counting->reads, 'D3: findRulesByType() tem a sua chave');
        $this->assertCount(1, $typed, 'D3: e a sua resposta');
        $catalog->findRulesByTypeWithInactive('s', 't', ['rent' => 5]);
        $this->assertEquals(['x' => 1, 't' => 1], $counting->reads, 'D3: só os filtros reservados dividem o cache');
        $catalog->findRulesByTypeWithInactive('s', 't', ['reference_date' => '2026-02-01']);
        $catalog->findRulesByTypeWithInactive('s', 't', ['reference_date' => new DateTimeImmutable('2026-02-01 18:00')]);
        $this->assertEquals(['x' => 2, 't' => 1], $counting->reads, 'D3: o dia de reference_date na chave');
        $this->assertThrows(LegacyVocabularyException::class, fn() => $catalog->findRulesByTypeWithInactive('s', 't', ['codigo_plano' => 'L']), 'D3: filtro recusado vai ao catálogo');
        $this->assertThrows(LegacyVocabularyException::class, fn() => $catalog->findRulesByTypeWithInactive('s', 't', ['codigo_plano' => 'L']));
        $this->assertEquals(['x' => 4, 't' => 1], $counting->reads, 'D3: e não vai para o cache');
        $this->assertEquals('missing', RulePrecedence::findRuleState($catalog, 's', 't', 'x', ['reference_date' => '2026-02-01'])->kind->value, 'D3: findRuleState() pelo cache');
        $this->assertEquals('inactive', RulePrecedence::findRuleState($catalog, 's', 't', null)->kind->value, 'D3: desligada pelo cache');
        $catalog->invalidate();
        $catalog->findRulesByTypeWithInactive('s', 't');
        $this->assertEquals(5, $counting->reads['x'], 'D3: invalidate() vale para a consulta nova');

        if (extension_loaded('pdo_sqlite')) {
            $pdo = self::sqlite();
            $pdo->exec("INSERT INTO business_rule (code, name, rule_type, scope, active, valid_until) VALUES ('old', 'old', 't', 's', 'N', '2026-01-31'), ('on', 'on', 't', 's', 'Y', '2026-01-31')");
            $cached = CachedRuleCatalog::decorate(new PdoRuleCatalog($pdo), new ArrayCache(fn(): int => $this->now));
            $march = $cached->withAsOf(new DateTimeImmutable('2026-03-01'));
            $this->assertEquals(CachedRuleStateDocumentMatrixCatalog::class, $march::class, 'D3: withAsOf() mantém a classe');
            $this->assertEquals(['on'], array_map(static fn(IRuleDefinition $r): string => $r->getCode(), $march->findRulesByTypeWithInactive('s', 't')), 'D3: o dia do withAsOf() recorta as desligadas');
            $this->assertEquals(['old', 'on'], array_map(static fn(IRuleDefinition $r): string => $r->getCode(), $cached->findRulesByTypeWithInactive('s', 't')), 'D3: e o original não, com a sua chave');
        }
    }

    private function testTheCacheKeepsTheDescription(): void
    {
        $cache = new ArrayCache(fn(): int => $this->now);
        $documents = [
            new DocumentRuleDefinition('income', 'payslip', 's', groupDescription: 'Proof of income'),
            new DocumentRuleDefinition('id', 'id_card', 's', DocumentRequirementMode::ONE_OF_SET, 'ids', null, 2, true, 'x'),
        ];
        $catalog = CachedRuleCatalog::decorate(new InMemoryRuleCatalog([], $documents), $cache);
        $miss = $catalog->findDocumentRules('s', 'x');
        $hit = $catalog->findDocumentRules('s', 'x');
        $this->assertTrue($miss == $documents && $hit == $documents, 'D5: a descrição volta do cache, e a ausência também');
        $this->assertEquals(['Proof of income', null], array_map(static fn(DocumentRuleDefinition $d): ?string => $d->getGroupDescription(), $hit), 'D5: pelo cache');
        $entry = null;
        $documentsKey = '';
        foreach ($cache->keys() as $key) {
            $value = $cache->get($key);
            if (is_array($value) && isset($value['documents'])) {
                $entry = $value;
                $documentsKey = $key;
            }
        }
        $this->assertTrue(is_array($entry) && $entry['documents'][0]['groupDescription'] === 'Proof of income', 'D5: guardada quando existe');
        $this->assertFalse(array_key_exists('groupDescription', $entry['documents'][1] ?? []), 'D5: a entrada sem descrição é a de 2.16.0');
        $this->assertEquals(['groupCode', 'documentTypeCode', 'scope', 'requirementMode', 'alternativeSetCode', 'conditionExpression', 'sortOrder', 'active', 'scenario'], array_keys($entry['documents'][1]), 'D5: o formato de 2.16.0');

        // An entry written by 2.16.0 (no groupDescription) reads back without a description; a wrong type is a miss
        $legacy = $entry;
        unset($legacy['documents'][0]['groupDescription']);
        $cache->plant($documentsKey, $legacy, 60);
        $this->assertTrue($catalog->findDocumentRules('s', 'x')[0]->getGroupDescription() === null, 'D5: entrada de 2.16.0 lida sem descrição');
        $broken = $entry;
        $broken['documents'][0]['groupDescription'] = 12;
        $errors = new InMemoryFeatureFlagErrorReporter();
        $reported = CachedRuleCatalog::decorate(new InMemoryRuleCatalog([], $documents), $cache, reporter: $errors);
        $cache->plant($documentsKey, $broken, 60);
        $this->assertEquals('Proof of income', $reported->findDocumentRules('s', 'x')[0]->getGroupDescription(), 'D5: tipo errado = miss, a resposta vem do catálogo');
        $this->assertCount(1, $errors->entries(), 'D5: reportado');
        $this->assertTrue(str_contains($errors->entries()[0]['error']->getMessage(), 'groupDescription'), 'D5: o campo na mensagem');
        $this->assertEquals('Proof of income', $cache->get($documentsKey)['documents'][0]['groupDescription'], 'D5: a entrada foi substituída');

        $foreign = new class implements IDocumentRuleDefinition {
            public function getGroupCode(): string
            {
                return 'g';
            }

            public function getScope(): string
            {
                return 's';
            }

            public function getScenario(): ?string
            {
                return null;
            }

            public function getDocumentTypeCode(): string
            {
                return 'doc';
            }

            public function getRequirementMode(): DocumentRequirementMode
            {
                return DocumentRequirementMode::ALL;
            }

            public function getAlternativeSetCode(): ?string
            {
                return null;
            }

            public function getConditionExpression(): ?string
            {
                return null;
            }

            public function getSortOrder(): int
            {
                return 0;
            }

            public function isActive(): bool
            {
                return true;
            }
        };
        $own = CachedRuleCatalog::decorate(new InMemoryRuleCatalog([], [$foreign]), new ArrayCache(fn(): int => $this->now), catalogId: 'own');
        $own->findDocumentRules('s');
        $this->assertTrue($own->findDocumentRules('s')[0]->getGroupDescription() === null, 'D5: uma classe de fora, sem a interface filha, sem descrição');
    }

    // =====================================================================
    // D1/D5/D7: the SQL
    // =====================================================================

    /**
     * RN of D1/D5: without the new mapping, the SQL of the four reads is the text of 2.16.0, byte for byte (the strings
     * below were recorded from the PdoRuleCatalog of 2.16.0, main fd4441d).
     */
    private function testSqlOfTheActiveReadsIsThatOf2_16(): void
    {
        $pdo = self::sqlite(recording: true);
        $pdo->reset();
        $catalog = new PdoRuleCatalog($pdo);
        $catalog->findRules('s', 'x', ['product_code' => 'P', 'rent' => 1]);
        $catalog->findRules('s');
        $catalog->findRulesByType('s', 't', ['plan_code' => 'L']);
        $catalog->withAsOf(new DateTimeImmutable('2026-03-01'))->findRulesByType('s', 't');
        $catalog->findRuleByCode('c');
        $catalog->withAsOf(new DateTimeImmutable('2026-03-01'))->findRuleByCode('c');
        $catalog->findDocumentRules('s', 'x');
        $catalog->findDocumentRules('s');
        (new PdoRuleCatalog($pdo, columns: ['group_description' => null]))->findDocumentRules('s');
        $columns = self::COLUMNS;
        $documents = 'SELECT g.code AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.sort_order AS sort_order, t.active AS active FROM document_requirement_group g INNER JOIN document_requirement t ON t.group_id = g.id WHERE g.active = \'Y\' AND t.active = \'Y\' AND g.scope = :scope';
        $this->assertEquals([
            "SELECT {$columns} FROM business_rule WHERE active = 'Y' AND (scope = :scope OR scope IS NULL OR scope = '') AND (scenario = :scenario OR scenario IS NULL OR scenario = '') AND (product_code IS NULL OR product_code = '' OR product_code = :f_product_code) AND (plan_code IS NULL OR plan_code = '') ORDER BY priority DESC, code",
            "SELECT {$columns} FROM business_rule WHERE active = 'Y' AND (scope = :scope OR scope IS NULL OR scope = '') AND (scenario IS NULL OR scenario = '') AND (product_code IS NULL OR product_code = '') AND (plan_code IS NULL OR plan_code = '') ORDER BY priority DESC, code",
            "SELECT {$columns} FROM business_rule WHERE active = 'Y' AND (scope = :scope OR scope IS NULL OR scope = '') AND (product_code IS NULL OR product_code = '') AND (plan_code IS NULL OR plan_code = '' OR plan_code = :f_plan_code) AND rule_type = :rule_type ORDER BY priority DESC, code",
            "SELECT {$columns} FROM business_rule WHERE active = 'Y' AND (scope = :scope OR scope IS NULL OR scope = '') AND (product_code IS NULL OR product_code = '') AND (plan_code IS NULL OR plan_code = '') AND (valid_from IS NULL OR valid_from <= :as_of_from) AND (valid_until IS NULL OR valid_until >= :as_of_until) AND rule_type = :rule_type ORDER BY priority DESC, code",
            "SELECT {$columns} FROM business_rule WHERE active = 'Y' AND code = :code",
            "SELECT {$columns} FROM business_rule WHERE active = 'Y' AND code = :code AND (valid_from IS NULL OR valid_from <= :as_of_from) AND (valid_until IS NULL OR valid_until >= :as_of_until)",
            "{$documents} AND (g.scenario = :scenario OR g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
            "{$documents} AND (g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
            "{$documents} AND (g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
        ], $pdo->statements, 'D1/D5: o SQL das leituras ativas é o de 2.16.0');

        $pdo->reset();
        self::migrate($pdo);
        (new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))->findDocumentRules('s');
        (new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))->findRules('s');
        $this->assertEquals(
            str_replace(' FROM document_requirement_group g', ', g.description AS group_description FROM document_requirement_group g', "{$documents} AND (g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id"),
            $pdo->statements[0],
            'D5: com o mapeamento, a descrição por último'
        );
        $this->assertEquals("SELECT {$columns} FROM business_rule WHERE active = 'Y' AND (scope = :scope OR scope IS NULL OR scope = '') AND (scenario IS NULL OR scenario = '') AND (product_code IS NULL OR product_code = '') AND (plan_code IS NULL OR plan_code = '') ORDER BY priority DESC, code", $pdo->statements[1], 'D5: a regra não lê a descrição do grupo');
    }

    private function testSqlOfTheStateRead(): void
    {
        $pdo = self::sqlite(recording: true);
        $pdo->reset();
        $catalog = new PdoRuleCatalog($pdo);
        $catalog->findRulesByTypeWithInactive('s', 't', ['product_code' => 'P']);
        $catalog->withAsOf(new DateTimeImmutable('2026-03-01 23:59'))->findRulesByTypeWithInactive('s', 't');
        (new PdoRuleCatalog($pdo, 'main', ['rule' => 'business_rule'], ['active' => 'active', 'rule_type' => 'rule_type']))->findRulesByTypeWithInactive('s', 't');
        $columns = self::COLUMNS;
        $this->assertEquals([
            "SELECT {$columns} FROM business_rule WHERE (scope = :scope OR scope IS NULL OR scope = '') AND (product_code IS NULL OR product_code = '' OR product_code = :f_product_code) AND (plan_code IS NULL OR plan_code = '') AND rule_type = :rule_type ORDER BY priority DESC, code",
            "SELECT {$columns} FROM business_rule WHERE (scope = :scope OR scope IS NULL OR scope = '') AND (product_code IS NULL OR product_code = '') AND (plan_code IS NULL OR plan_code = '') AND rule_type = :rule_type AND (active = 'Y' OR ((valid_from IS NULL OR valid_from <= :as_of_from) AND (valid_until IS NULL OR valid_until >= :as_of_until))) ORDER BY priority DESC, code",
            "SELECT {$columns} FROM main.business_rule WHERE (scope = :scope OR scope IS NULL OR scope = '') AND (product_code IS NULL OR product_code = '') AND (plan_code IS NULL OR plan_code = '') AND rule_type = :rule_type ORDER BY priority DESC, code",
        ], $pdo->statements, 'D1: uma consulta, sem active = \'Y\', a janela do withAsOf() só para as desligadas');

        // Real column names and the optional columns
        $pdo->exec('CREATE TABLE regras AS SELECT * FROM business_rule WHERE 1 = 0');
        $pdo->exec('ALTER TABLE regras RENAME COLUMN active TO ligada');
        $pdo->exec('ALTER TABLE regras RENAME COLUMN rule_type TO tipo');
        $pdo->exec("INSERT INTO regras (code, name, tipo, scope, ligada, valid_until) VALUES ('a', 'a', 't', 's', 'Y', '2026-01-31'), ('b', 'b', 't', 's', 'N', '2026-01-31'), ('c', 'c', 't', 's', 'N', NULL)");
        $pdo->reset();
        $mapped = new PdoRuleCatalog($pdo, '', ['rule' => 'regras'], ['active' => 'ligada', 'rule_type' => 'tipo', 'spec_json' => 'spec_json']);
        $read = $mapped->withAsOf(new DateTimeImmutable('2026-02-01'))->findRulesByTypeWithInactive('s', 't');
        $this->assertEquals(['a+', 'c-'], array_map(static fn(IRuleDefinition $r): string => $r->getCode() . ($r->isActive() ? '+' : '-'), $read), 'D1: colunas reais, a ligada fora da janela e a desligada dentro');
        $this->assertTrue(str_contains($pdo->statements[0], "(ligada = 'Y' OR ((valid_from IS NULL") && str_contains($pdo->statements[0], 'tipo AS rule_type') && str_contains($pdo->statements[0], ', spec_json FROM regras'), 'D1: o mapa de colunas vale para a consulta nova');
        $this->assertEquals('missing', RulePrecedence::findRuleState($mapped->withAsOf(new DateTimeImmutable('2026-02-01')), 's', 't')->kind->value, 'D2: ligada fora do withAsOf() = Missing');
        $this->assertEquals('active', RulePrecedence::findRuleState($mapped->withAsOf(new DateTimeImmutable('2026-01-31')), 's', 't')->kind->value, 'D2: dentro do withAsOf()');
        $this->assertEquals('missing', RulePrecedence::findRuleState($mapped, 's', 't', null, ['reference_date' => '2026-02-01'])->kind->value, 'D2: ligada fora da reference_date = Missing');
    }

    private function testPdoDescription(PDO $pdo, string $label): void
    {
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope, scenario, sort_order, active) VALUES (1, 'income', 's', NULL, 1, 'Y'), (2, 'id', 's', 'x', 2, 'Y'), (3, 'empty', 's', NULL, 3, 'Y')");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code, requirement_mode, alternative_set_code, sort_order, active) VALUES (1, 1, 'payslip', 'all', NULL, 1, 'Y'), (2, 2, 'id_card', 'one_of_set', 'ids', 2, 'Y'), (3, 3, 'other', 'all', NULL, 3, 'Y')");
        $before = (new PdoRuleCatalog($pdo))->findDocumentRules('s', 'x');
        $this->assertEquals([null, null, null], array_map(static fn(DocumentRuleDefinition $d): ?string => $d->getGroupDescription(), $before), "D5 {$label}: sem a migração e sem o mapeamento, sem descrição");
        $this->assertThrows(\Antevemus\ASpecification\Engine\Exceptions\RuleEngineException::class, fn() => (new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))->findDocumentRules('s'), "D5 {$label}: o mapeamento sem a coluna falha como consulta");

        self::migrate($pdo);
        $pdo->exec("UPDATE document_requirement_group SET description = 'Proof of income' WHERE id = 1");
        $pdo->exec("UPDATE document_requirement_group SET description = '' WHERE id = 3");
        $this->assertTrue($before == (new PdoRuleCatalog($pdo))->findDocumentRules('s', 'x'), "D5 {$label}: depois da migração, sem o mapeamento, a mesma resposta");
        $after = (new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))->findDocumentRules('s', 'x');
        $this->assertEquals(['payslip' => 'Proof of income', 'id_card' => null, 'other' => null], array_combine(
            array_map(static fn(DocumentRuleDefinition $d): string => $d->getDocumentTypeCode(), $after),
            array_map(static fn(DocumentRuleDefinition $d): ?string => $d->getGroupDescription(), $after)
        ), "D5 {$label}: a descrição, NULL e '' = null");
        $this->assertTrue($after[1] == $before[1], "D5 {$label}: o resto da exigência igual");
        $merged = new PdoRuleCatalog($pdo, columns: [...PdoRuleCatalog::COLUMNS_SINCE_2_4, ...PdoRuleCatalog::COLUMNS_SINCE_2_17]);
        $this->assertEquals('Proof of income', $merged->findDocumentRules('s')[0]->getGroupDescription(), "D5 {$label}: combinado com outro mapeamento");
        $this->assertEquals(['group_description' => 'description'], PdoRuleCatalog::COLUMNS_SINCE_2_17);
        $this->assertEquals(['group_description'], PdoRuleCatalog::GROUP_COLUMNS_SINCE_2_17);
        $this->assertEquals('description', $merged->getColumns()['group_description'], "D5 {$label}: getColumns()");
        $this->assertFalse(isset((new PdoRuleCatalog($pdo))->getColumns()['group_description']), "D5 {$label}: ausente por padrão");
        $this->assertFalse(isset((new PdoRuleCatalog($pdo, columns: ['group_description' => null]))->getColumns()['group_description']), "D5 {$label}: null = ausente");
        $this->assertThrows(InvalidArgumentException::class, fn() => new PdoRuleCatalog($pdo, columns: ['group_description' => 'a b']), "D5 {$label}: identificador");
        $unknown = $this->assertThrows(InvalidArgumentException::class, fn() => new PdoRuleCatalog($pdo, columns: ['label' => 'label']));
        $this->assertEquals('Unknown rule catalog column "label". Expected one of: ' . implode(', ', [...PdoRuleCatalog::canonicalColumns(), 'spec_json']) . '.', $unknown->getMessage(), "D5 {$label}: a mensagem de 2.12.0");
        $this->assertFalse(in_array('group_description', PdoRuleCatalog::canonicalColumns(), true), "D5 {$label}: fora das colunas canônicas");

        // A real name of its own
        $pdo->exec('ALTER TABLE document_requirement_group ADD COLUMN label VARCHAR(255)');
        $pdo->exec("UPDATE document_requirement_group SET label = 'Identity' WHERE id = 2");
        $renamed = (new PdoRuleCatalog($pdo, columns: ['group_description' => 'label']))->findDocumentRules('s', 'x');
        $this->assertEquals([null, 'Identity', null], array_map(static fn(DocumentRuleDefinition $d): ?string => $d->getGroupDescription(), $renamed), "D5 {$label}: nome real próprio");
        if (interface_exists(CacheInterface::class)) {
            $cached = CachedRuleCatalog::decorate(new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17), new ArrayCache(fn(): int => $this->now));
            $cached->findDocumentRules('s', 'x');
            $pdo->exec("UPDATE document_requirement_group SET description = 'Changed' WHERE id = 1");
            $this->assertEquals('Proof of income', $cached->findDocumentRules('s', 'x')[0]->getGroupDescription(), "D5 {$label}: a descrição pelo cache");
        }
    }

    // =====================================================================
    // D7: the property
    // =====================================================================

    /**
     * Generated catalogs (seed $seed): every query of the grid answered by every catalog of the pool equals the oracle;
     * `findRuleState()->rule` = findRule() always; the lists of D1 equal between memory and PDO.
     */
    private function property(int $seed, ?PDO $pdo, string $label): void
    {
        mt_srand($seed);
        $dates = [null, '2026-01-01', '2026-06-01', '2026-12-31'];
        $numbers = range(1, self::RULES_PER_SEED);
        shuffle($numbers);
        $rows = [];
        foreach ($numbers as $n) {
            $product = [null, null, '', 'P1', 'P2'][mt_rand(0, 4)];
            [$from, $until] = [$dates[mt_rand(0, 3)], $dates[mt_rand(0, 3)]];
            if ($from !== null && $until !== null && $until < $from) {
                [$from, $until] = [$until, $from];
            }
            $rows[] = [
                'code' => sprintf('R%02d', $n) . ['', 'a', 'B'][mt_rand(0, 2)],
                'name' => 'rule ' . $n,
                'rule_type' => ['t1', 't2', 't3', 't4', 't5', 't6'][mt_rand(0, 5)],
                'scope' => ['s', 's', null, '', 'other'][mt_rand(0, 4)],
                'scenario' => [null, null, '', 'x', 'y'][mt_rand(0, 4)],
                'product_code' => $product,
                'plan_code' => $product !== null && mt_rand(0, 2) === 0 ? 'L1' : null,
                'priority' => mt_rand(0, 3),
                'valid_from' => $from,
                'valid_until' => $until,
                'active' => mt_rand(0, 1) === 0 ? 'N' : 'Y',
            ];
        }
        $definitions = array_map(static fn(array $row): RuleDefinition => RuleDefinition::fromArray($row), $rows);
        $grid = [];
        foreach ([[], ['product_code' => 'P1'], ['product_code' => 'P1', 'plan_code' => 'L1'], ['product_code' => 'P2', 'reference_date' => '2026-07-01'], ['reference_date' => '2026-03-01', 'rent' => 9], ['product_code' => 'P1', 'plan_code' => 'L1', 'reference_date' => '2027-02-01'], ['plan_code' => 'L1', 'reference_date' => new DateTimeImmutable('2026-01-01 23:00')]] as $filters) {
            foreach (['s', 'other'] as $scope) {
                foreach (['t1', 't2', 't3', 't4', 't5', 't6', 'none'] as $type) {
                    foreach ([null, '', 'x', 'y', 'z'] as $scenario) {
                        $grid[] = [$scope, $type, $scenario, $filters];
                    }
                }
            }
        }

        $catalogs = [];   // label => [catalog, asOf]
        $memory = new InMemoryRuleCatalog($definitions);
        $catalogs['memória'] = [$memory, null];
        $withCache = interface_exists(CacheInterface::class);
        if ($withCache) {
            $catalogs['cache(memória)'] = [CachedRuleCatalog::decorate($memory, new ArrayCache(fn(): int => $this->now)), null];
            // 2.18.0 (forward 068): decorate() gives the library catalogs CachedRuleStateDocumentMatrixCatalog; the state
            // decorator without the matrix, a class of its own, answers too
            $catalogs['cache só do estado(memória)'] = [new CachedRuleStateCatalog($memory, new ArrayCache(fn(): int => $this->now)), null];
        }
        if ($pdo !== null) {
            $pdo->exec('DELETE FROM business_rule');
            $insert = $pdo->prepare('INSERT INTO business_rule (code, name, rule_type, scope, scenario, product_code, plan_code, priority, valid_from, valid_until, active) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($rows as $row) {
                $insert->execute([$row['code'], $row['name'], $row['rule_type'], $row['scope'], $row['scenario'], $row['product_code'], $row['plan_code'], $row['priority'], $row['valid_from'], $row['valid_until'], $row['active']]);
            }
            $pdoCatalog = new PdoRuleCatalog($pdo);
            $catalogs['PDO'] = [$pdoCatalog, null];
            foreach (['2026-03-01', '2027-02-01'] as $asOf) {
                $catalogs["PDO asOf {$asOf}"] = [$pdoCatalog->withAsOf(new DateTimeImmutable($asOf)), $asOf];
            }
            if ($withCache) {
                $cachedPdo = CachedRuleCatalog::decorate($pdoCatalog, new ArrayCache(fn(): int => $this->now));
                $catalogs['cache(PDO)'] = [$cachedPdo, null];
                $catalogs['cache(PDO) asOf 2026-03-01'] = [$cachedPdo->withAsOf(new DateTimeImmutable('2026-03-01')), '2026-03-01'];
                $catalogs['cache só do estado(PDO) asOf 2027-02-01'] = [(new CachedRuleStateCatalog($pdoCatalog, new ArrayCache(fn(): int => $this->now)))->withAsOf(new DateTimeImmutable('2027-02-01')), '2027-02-01'];
            }
        }

        $kinds = [];
        foreach ([1, 2] as $pass) {   // the second pass reads the cached catalogs from their entries
            foreach ($grid as [$scope, $type, $scenario, $filters]) {
                $reference = $filters['reference_date'] ?? null;
                $day = $reference instanceof DateTimeImmutable ? $reference->format('Y-m-d') : $reference;
                $lists = [];
                foreach ($catalogs as $name => [$catalog, $asOf]) {
                    $expected = self::oracle($rows, $scope, $type, $scenario, $filters['product_code'] ?? null, $filters['plan_code'] ?? null, array_values(array_filter([$day, $asOf])));
                    $state = RulePrecedence::findRuleState($catalog, $scope, $type, $scenario, $filters);
                    $rule = RulePrecedence::findRule($catalog, $scope, $type, $scenario, $filters);
                    $got = [$state->kind->value, $state->rule?->getCode(), array_map(static fn(IRuleDefinition $r): string => $r->getCode(), $state->inactive)];
                    $this->assertEquals($expected, $got, sprintf('D7 %s semente %d %s: oráculo (%s/%s/%s/%s)', $label, $seed, $name, $scope, $type, var_export($scenario, true), json_encode($filters)));
                    $this->assertTrue($state->rule == $rule && ($catalog !== $memory || $state->rule === $rule), "D7 {$label} {$name}: findRuleState()->rule = findRule()");
                    $this->assertTrue(!$state->isActive() || $state->inactive === [], "D7 {$label} {$name}: Active sem desligadas");
                    $this->exercised[$catalog::class] = true;
                    $kinds[$state->kind->value] = ($kinds[$state->kind->value] ?? 0) + 1;
                    if ($asOf === null) {
                        $lists[$name] = array_map(static fn(IRuleDefinition $r): string => $r->getCode() . ($r->isActive() ? '+' : '-'), $catalog->findRulesByTypeWithInactive($scope, $type, $filters));
                    }
                }
                $first = reset($lists);
                foreach ($lists as $name => $list) {
                    $this->assertEquals($first, $list, "D1 {$label} semente {$seed}: memória = {$name}, a mesma lista na mesma ordem");
                }
            }
        }
        // The generator reaches the three kinds, and the Missing that only the window explains
        $this->assertTrue(($kinds['active'] ?? 0) > 0 && ($kinds['inactive'] ?? 0) > 0 && ($kinds['missing'] ?? 0) > 0, "D7 {$label} semente {$seed}: os três estados aparecem (" . json_encode($kinds) . ')');
        $byWindow = 0;
        foreach ($grid as [$scope, $type, $scenario, $filters]) {
            $reference = $filters['reference_date'] ?? null;
            $day = $reference instanceof DateTimeImmutable ? $reference->format('Y-m-d') : $reference;
            $withWindow = self::oracle($rows, $scope, $type, $scenario, $filters['product_code'] ?? null, $filters['plan_code'] ?? null, array_values(array_filter([$day])));
            $withoutActiveOutOfWindow = self::oracle(array_values(array_filter($rows, static fn(array $r): bool => $r['active'] === 'N' || $day === null || self::inWindow($r, [$day]))), $scope, $type, $scenario, $filters['product_code'] ?? null, $filters['plan_code'] ?? null, array_values(array_filter([$day])));
            $byWindow += (int) ($withWindow[0] === 'missing' && $withoutActiveOutOfWindow[0] === 'inactive');
        }
        $this->assertTrue($byWindow > 0, "D7 {$label} semente {$seed}: a regra 2 (ligada fora da vigência vence a desligada) é exercitada ({$byWindow})");
        foreach ($grid as [$scope, $type, $scenario, $filters]) {
            $reference = $filters['reference_date'] ?? null;
            $day = $reference instanceof DateTimeImmutable ? $reference->format('Y-m-d') : $reference;
            $arguments = [$rows, $scope, $type, $scenario, $filters['product_code'] ?? null, $filters['plan_code'] ?? null, array_values(array_filter([$day]))];
            $kind = self::oracle(...$arguments)[0];
            $this->totals[$label][$kind] = ($this->totals[$label][$kind] ?? 0) + 1;
            // The negative control of forward 068 over the property: where the oracle of 2.17.0 answers another kind, the
            // implementation (equal to the oracle above, for every catalog of the pool) is rejected by it
            $before = self::oracleOf2_17(...$arguments)[0];
            if ($before !== $kind) {
                $this->totals[$label]["2.17 {$before}→{$kind}"] = ($this->totals[$label]["2.17 {$before}→{$kind}"] ?? 0) + 1;
            }
        }
        $this->totals[$label]['window'] = ($this->totals[$label]['window'] ?? 0) + $byWindow;
    }

    /**
     * The decision of D2 over the raw rows, written apart from the library: [kind, rule code, inactive codes]; on Active
     * the inactive candidates are not looked for (decision of the coordinator), so the list is empty. Since 2.18.0
     * (forward 068, D1) only a generic candidate (no plan and no product, null or '' in both) decides between Missing
     * (active out of its window) and Inactive (switched off); the list keeps every candidate switched off.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $days The validity days that apply (reference_date, the catalog's own)
     * @return array{string, ?string, list<string>}
     */
    private static function oracle(array $rows, string $scope, string $type, ?string $scenario, ?string $product, ?string $plan, array $days): array
    {
        [$on, $off, $outOfWindow] = self::candidates($rows, $scope, $type, $scenario, $product, $plan, $days);
        if ($on !== []) {
            return ['active', $on[0]['code'], []];
        }
        $generic = static fn(array $r): bool => ($r['product_code'] ?? '') === '' && ($r['plan_code'] ?? '') === '';
        $inactive = array_map(static fn(array $r): string => $r['code'], $off);
        if (array_filter($outOfWindow, $generic) !== []) {
            return ['missing', null, $inactive];
        }

        return [array_filter($off, $generic) !== [] ? 'inactive' : 'missing', null, $inactive];
    }

    /**
     * The decision of 2.17.0 (forward 066), kept as the negative control of forward 068: any active candidate out of its
     * window makes the state Missing, and any candidate switched off makes it Inactive.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $days
     * @return array{string, ?string, list<string>}
     */
    private static function oracleOf2_17(array $rows, string $scope, string $type, ?string $scenario, ?string $product, ?string $plan, array $days): array
    {
        [$on, $off, $outOfWindow] = self::candidates($rows, $scope, $type, $scenario, $product, $plan, $days);
        if ($on !== []) {
            return ['active', $on[0]['code'], []];
        }
        $inactive = array_map(static fn(array $r): string => $r['code'], $off);
        if ($outOfWindow !== []) {
            return ['missing', null, $inactive];
        }

        return [$inactive !== [] ? 'inactive' : 'missing', null, $inactive];
    }

    /**
     * The candidates of a query over the raw rows: the active ones within the window and the inactive ones within the
     * window, both in the order of the precedence, and the active ones out of the window.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<string> $days
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private static function candidates(array $rows, string $scope, string $type, ?string $scenario, ?string $product, ?string $plan, array $days): array
    {
        $scenario = $scenario === '' ? null : $scenario;
        $applicable = [];
        foreach ($rows as $r) {
            $ruleScenario = ($r['scenario'] ?? '') === '' ? null : $r['scenario'];
            if ($r['rule_type'] !== $type || !in_array($r['scope'], [null, '', $scope], true) || ($ruleScenario !== null && $ruleScenario !== $scenario)) {
                continue;
            }
            if (($r['product_code'] ?? '') !== '' && $r['product_code'] !== $product) {
                continue;
            }
            if (($r['plan_code'] ?? '') !== '' && $r['plan_code'] !== $plan) {
                continue;
            }
            $applicable[] = $r;
        }
        $on = array_values(array_filter($applicable, static fn(array $r): bool => $r['active'] === 'Y' && self::inWindow($r, $days)));
        $off = array_values(array_filter($applicable, static fn(array $r): bool => $r['active'] === 'N' && self::inWindow($r, $days)));
        $outOfWindow = array_filter($applicable, static fn(array $r): bool => $r['active'] === 'Y' && !self::inWindow($r, $days));
        $order = static function (array $a, array $b): int {
            $key = static fn(array $r): array => [($r['scenario'] ?? '') !== '' ? 1 : 0, ($r['plan_code'] ?? '') !== '' ? 2 : (($r['product_code'] ?? '') !== '' ? 1 : 0), $r['priority']];
            [$ka, $kb] = [$key($a), $key($b)];
            for ($i = 0; $i < 3; $i++) {
                if ($ka[$i] !== $kb[$i]) {
                    return $kb[$i] <=> $ka[$i];
                }
            }

            return strcmp($a['code'], $b['code']);
        };
        usort($on, $order);
        usort($off, $order);

        return [$on, $off, array_values($outOfWindow)];
    }

    /** @param list<string> $days */
    private static function inWindow(array $row, array $days): bool
    {
        foreach ($days as $day) {
            if (($row['valid_from'] !== null && $row['valid_from'] > $day) || ($row['valid_until'] !== null && $row['valid_until'] < $day)) {
                return false;
            }
        }

        return true;
    }

    // =====================================================================
    // D8: the examples
    // =====================================================================

    private function testExample224(): void
    {
        $pdo = self::sqlite();
        self::migrate($pdo);

        // DOC 22.4 >>>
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
        $r1 = $notice->kind;
        $r2 = $notice->rule->getIntValue();
        $r3 = $notice->inactive;
        $r4 = RulePrecedence::restrictionOf($notice->rule);

        $income = RulePrecedence::findRuleState($catalog, 'claim', 'income_ratio', null, $gold);
        $r5 = $income->kind;
        $r9 = $income->inactive[0]->getCode();

        $r6 = RulePrecedence::findRuleState($catalog, 'claim', 'max_rent', null, $gold)->kind;
        $r7 = RulePrecedence::findRuleState($catalog, 'claim', 'max_term', null, $gold)->kind;

        $r8 = $catalog->findDocumentRules('claim')[0]->getGroupDescription();
        // <<< DOC 22.4
        $this->assertTranscribed('22.4', 'DOC 22.4', 2);
        $this->assertEquals([RuleStateKind::Active, 30, [], RuleRestriction::None], [$r1, $r2, $r3, $r4], 'exemplo 22.4: a genérica ligada, a do plano desligada não a anula, sem desligadas em Active');
        $this->assertEquals([RuleStateKind::Inactive, 'income_check', RuleStateKind::Missing, RuleStateKind::Missing], [$r5, $r9, $r6, $r7], 'exemplo 22.4: desligada, ligada fora da vigência, nenhuma');
        $this->assertEquals('Proof of income of the tenant', $r8, 'exemplo 22.4: o rótulo do grupo');
    }

    private function testExample232(): void
    {
        $pdo = self::sqlite();
        foreach (['business_rule', 'document_requirement_group', 'document_requirement'] as $table) {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN updated_at VARCHAR(20)");
        }
        // The rules of example 23, as inserted
        $pdo->exec("INSERT INTO business_rule (code, name, rule_type, int_value, scope, scenario, updated_at) VALUES
    ('notice', 'Notice window', 'claim_notice', 30, 'claim', NULL, '2026-10-21 09:00:00'),
    ('notice_vacant', 'Notice window, vacant', 'claim_notice', 45, 'claim', 'vacant', '2026-10-21 09:00:00')");
        $cache = new ArrayCache(fn(): int => $this->now);

        // DOC 23.2 >>>
        $rules = new PdoRuleCatalog($pdo);
        $version = new MemoizedCatalogVersion(PdoCatalogVersion::forRuleCatalog($pdo, $rules, 'updated_at'), seconds: 5);
        $catalog = CachedRuleCatalog::decorate($rules, $cache, ttl: 60, version: $version);

        $r1 = RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'vacant')->getIntValue();
        $r2 = RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'occupied')->getIntValue();
        $r3 = RulePrecedence::findRuleState($catalog, 'claim', 'claim_notice', 'vacant')->kind;

        $pdo->exec("UPDATE business_rule SET int_value = 90, updated_at = '2026-10-21 10:00:00' WHERE code = 'notice_vacant'");
        $r4 = RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'vacant')->getIntValue();
        $version->forget();
        $r5 = RulePrecedence::findRule($catalog, 'claim', 'claim_notice', 'vacant')->getIntValue();
        // <<< DOC 23.2
        $this->assertTranscribed('23.2', 'DOC 23.2', 5);
        $this->assertEquals([45, 30, RuleStateKind::Active, 45, 90], [$r1, $r2, $r3, $r4, $r5], 'exemplo 23.2: a janela e o forget()');
        $this->assertTrue($catalog instanceof CachedRuleStateCatalog, 'exemplo 23.2: o decorador com o estado');
    }

    private function testExamplesAreTheSameInBothLanguages(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (self::EXAMPLES as $number => $page) {
            $english = ReadmeBlocks::of("{$root}/docs/en/{$page}", $number);
            $portuguese = ReadmeBlocks::of("{$root}/docs/pt-BR/{$page}", $number);
            $this->assertCount(1, $english, "um bloco PHP no exemplo {$number} (EN)");
            $this->assertCount(1, $portuguese, "um bloco PHP no exemplo {$number} (pt-BR)");
            $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), "exemplo {$number}: bloco igual fora os comentários");
            $text = (string) file_get_contents("{$root}/docs/en/{$page}") . (string) file_get_contents("{$root}/docs/pt-BR/{$page}");
            foreach (['docs/addenda', 'docs/contratos', '_reversa'] as $internal) {
                $this->assertFalse(str_contains($text, $internal), "{$page}: nada interno ({$internal})");
            }
        }
    }

    /**
     * The code between the markers is the block of the example, token by token, with an expression the page shows bare
     * kept as `$rN = <expression>`; the `use` lines of the block are imports of this file.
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
        $block = ReadmeBlocks::of(dirname(__DIR__, 2) . '/docs/en/' . self::EXAMPLES[$number], $number)[0] ?? '';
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

        // 1. The pool of the property: every concrete class of src/ implementing IRuleStateCatalog, found by reading the
        // declarations (an implements of the interface, of an interface that extends it, or an extends of such a class);
        // the test doubles of this file live outside src/
        $declarations = [];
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
                        'parents' => array_map(static fn(string $p): string => substr((string) strrchr('\\' . $p, '\\'), 1), $parents),
                    ];
                }
            }
        }
        $implementing = ['IRuleStateCatalog' => true];
        do {
            $grew = false;
            foreach ($declarations as $short => $declaration) {
                if (!isset($implementing[$short]) && array_intersect($declaration['parents'], array_keys($implementing)) !== []) {
                    $implementing[$short] = true;
                    $grew = true;
                }
            }
        } while ($grew);
        $concrete = [];
        foreach (array_keys($implementing) as $short) {
            if (($declarations[$short]['concrete'] ?? false) === true) {
                $concrete[] = $declarations[$short]['class'];
            }
        }
        sort($concrete);
        $pool = self::POOL;
        sort($pool);
        $this->assertEquals($pool, $concrete, 'guarda: toda classe concreta da lib com IRuleStateCatalog está no pool da propriedade');
        foreach ($concrete as $class) {
            $this->assertTrue((new \ReflectionClass($class))->implementsInterface(IRuleStateCatalog::class), "guarda: {$class} implementa a capacidade (reflexão)");
            $cacheClass = str_starts_with($class, 'Antevemus\\ASpecification\\Cache\\');
            $pdoClass = $class === PdoRuleCatalog::class;
            if ((!$cacheClass || interface_exists(CacheInterface::class)) && (!$pdoClass || $withPdo)) {
                $this->assertTrue(isset($this->exercised[$class]), "guarda: {$class} respondeu à propriedade");
            }
        }

        // 2. The files: every file of src/ at @version 2.17.0 that names forward 066 is declared here
        $touched = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $code = $file->getExtension() === 'php' ? (string) file_get_contents($file->getPathname()) : '';
            if ((str_contains($code, '@version    2.17.0') || str_contains($code, '@version    2.18.0')) && str_contains($code, 'forward 066')) {
                $touched[] = substr($file->getPathname(), strlen($folder) + 1, -4);
            }
        }
        sort($touched);
        $declared = [...self::NEW_FILES, ...self::CHANGED_FILES];
        sort($declared);
        $this->assertEquals($declared, $touched, 'guarda: todo arquivo de src/ em @version 2.17.0 (ou 2.18.0, mudado de novo pelo forward 068) do forward 066 está declarado aqui, novo ou mudado');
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
            $this->assertTrue(str_contains($code, 'declare(strict_types=1);') && ($new ? str_contains($code, '2.17.0, forward 066, D') : str_contains($code, '2.17.0') && str_contains($code, 'forward 066')), "{$file}: strict types, e o docblock diz o que a 2.17.0 trouxe");
            foreach ($patterns as $pattern) {
                $this->assertTrue(preg_match($pattern, $file . '.php') === 0, "{$file}: no escopo de mutação (fora de {$pattern})");
            }
        }
    }

    // =====================================================================
    // Support
    // =====================================================================

    /** A version that answers its values in order, failing first `$failures` times; counts its reads. */
    private static function scriptedVersion(): object
    {
        return new class implements ICatalogVersion {
            /** @var list<string> */
            public array $values = ['v'];
            public int $reads = 0;
            public int $failures = 0;

            public function catalogVersion(): string
            {
                $this->reads++;
                if ($this->failures > 0) {
                    $this->failures--;
                    throw new RuntimeException('version unreadable');
                }

                return count($this->values) > 1 ? (string) array_shift($this->values) : $this->values[0];
            }
        };
    }

    /** A catalog with neither IRuleTypeCatalog nor IRuleStateCatalog. */
    private static function plainCatalog(IRuleCatalog $inner): IRuleCatalog
    {
        return new class ($inner) implements IRuleCatalog {
            public function __construct(private readonly IRuleCatalog $inner)
            {
            }

            public function findRules(string $scope, ?string $scenario = null, array $filters = []): array
            {
                return $this->inner->findRules($scope, $scenario, $filters);
            }

            public function findDocumentRules(string $scope, ?string $scenario = null): array
            {
                return $this->inner->findDocumentRules($scope, $scenario);
            }

            public function findRuleByCode(string $code): ?IRuleDefinition
            {
                return $this->inner->findRuleByCode($code);
            }
        };
    }

    /**
     * A state catalog that counts its reads of a type: `t` = findRulesByType(), `x` = with the inactive ones (a test
     * double of this file, outside src/ and so outside the pool guard).
     */
    private static function countingStateCatalog(InMemoryRuleCatalog $inner): IRuleCatalog&IRuleStateCatalog
    {
        return new class ($inner) implements IRuleCatalog, IRuleStateCatalog {
            /** @var array<string, int> */
            public array $reads = [];

            public function __construct(private readonly InMemoryRuleCatalog $inner)
            {
            }

            public function findRules(string $scope, ?string $scenario = null, array $filters = []): array
            {
                return $this->inner->findRules($scope, $scenario, $filters);
            }

            public function findDocumentRules(string $scope, ?string $scenario = null): array
            {
                return $this->inner->findDocumentRules($scope, $scenario);
            }

            public function findRuleByCode(string $code): ?IRuleDefinition
            {
                return $this->inner->findRuleByCode($code);
            }

            public function findRulesByType(string $scope, string $ruleType, array $filters = []): array
            {
                $this->reads['t'] = ($this->reads['t'] ?? 0) + 1;

                return $this->inner->findRulesByType($scope, $ruleType, $filters);
            }

            public function findRulesByTypeWithInactive(string $scope, string $ruleType, array $filters = []): array
            {
                $this->reads['x'] = ($this->reads['x'] ?? 0) + 1;

                return $this->inner->findRulesByTypeWithInactive($scope, $ruleType, $filters);
            }
        };
    }

    /** The tables of the reference DDL in a SQLite in memory. */
    private static function sqlite(bool $recording = false): PDO
    {
        $pdo = $recording ? new PdoRecordingPdo('sqlite::memory:') : new PDO('sqlite::memory:');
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

    /** Runs the migration 2.17.0 of the header of the DDL, as written there. */
    private static function migrate(PDO $pdo): void
    {
        if (preg_match('/^--   (ALTER TABLE document_requirement_group ADD COLUMN description [^;]+);/m', (string) file_get_contents(self::DDL), $alter) !== 1) {
            throw new RuntimeException('the migration 2.17.0 is not in the header of the DDL');
        }
        $pdo->exec($alter[1]);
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
