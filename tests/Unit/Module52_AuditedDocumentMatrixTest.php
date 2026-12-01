<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Unit;

use Antevemus\ASpecification\AbstractSpecification;
use Antevemus\ASpecification\Cache\CachedRuleCatalog;
use Antevemus\ASpecification\Cache\PdoCatalogVersion;
use Antevemus\ASpecification\Contracts\Engine\IDocumentRequirementStore;
use Antevemus\ASpecification\Engine\DocumentRequirementChangeCandidate;
use Antevemus\ASpecification\Engine\DocumentRequirementDrift;
use Antevemus\ASpecification\Engine\DocumentRequirementEditor;
use Antevemus\ASpecification\Engine\DocumentRequirementEntity;
use Antevemus\ASpecification\Engine\DocumentRequirementKey;
use Antevemus\ASpecification\Engine\DocumentRequirementMode;
use Antevemus\ASpecification\Engine\DocumentRequirementRevision;
use Antevemus\ASpecification\Engine\DocumentRequirementSnapshot;
use Antevemus\ASpecification\Engine\DocumentRuleDefinition;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementChangeRefusedException;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementDriftException;
use Antevemus\ASpecification\Engine\Exceptions\DocumentRequirementNotFoundException;
use Antevemus\ASpecification\Engine\Exceptions\InvalidRuleChangeReasonException;
use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogEditorException;
use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use Antevemus\ASpecification\Engine\Exceptions\StaleRuleChangeException;
use Antevemus\ASpecification\Engine\InMemoryDocumentRequirementStore;
use Antevemus\ASpecification\Engine\PdoDocumentRequirementStore;
use Antevemus\ASpecification\Engine\PdoRuleCatalog;
use Antevemus\ASpecification\Engine\RuleCatalogEditor;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalogStore;
use Antevemus\ASpecification\Engine\RuleChangeKind;
use Antevemus\ASpecification\Engine\RuleDriftKind;
use Antevemus\ASpecification\Engine\RuleSnapshot;
use Antevemus\ASpecification\Persistence\PdoTransactionManager;
use Antevemus\ASpecification\Results\SpecificationResult;
use Antevemus\ASpecification\Spec;
use Antevemus\ASpecification\StateMachine\Persistence\InMemory\InMemoryTransactionManager;
use Antevemus\ASpecification\Tests\Support\ArrayCache;
use Antevemus\ASpecification\Tests\Support\CountingSpecification;
use Antevemus\ASpecification\Tests\Support\FailingDocumentRequirementStore;
use Antevemus\ASpecification\Tests\Support\PdoRecordingPdo;
use Antevemus\ASpecification\Tests\Support\ReadmeBlocks;
use Antevemus\ASpecification\Tests\TestCase;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionClass;
use RuntimeException;
use Throwable;

/**
 * Module52_AuditedDocumentMatrixTest - Forward 067 (2.17.0): audited, versioned writes to the document requirement
 * matrix, molded on Module 47 (forward 060).
 *
 * - D2: DocumentRequirementKey, the natural key of a requirement and its canonical text (null and '' apart, any
 *   character, only the canonical form read back);
 * - D6: the canonical photos of a group and of a requirement pinned by golden texts and hashes (a change of the form
 *   is MAJOR) and computed again by an oracle of the test; the photo of a requirement carries the code, the scope and
 *   the scenario of its group, never its `active` nor its `sort_order`; `description` reserved and null;
 * - D3/D4/RN-05 of 060: setGroupActive(), updateGroup(), setRequirementActive(), updateRequirement() over
 *   InMemoryDocumentRequirementStore and PdoDocumentRequirementStore (the same contract battery, runContract()): the
 *   editable columns only, identity columns refused, a mode other than all without an alternative set refused, the
 *   condition trimmed, empty as null, at most 255 characters and checked by the grammar of the engine; no-op and
 *   state already requested refused as Stale; no message repeats a value or the reason;
 * - D5: compare-and-set of the version with and without expectedVersion; two connections, the loser gets Stale and
 *   writes nothing (a SQLite file in WAL, and PostgreSQL, MySQL and MariaDB with ASPEC_PDO_*);
 * - D6: switching a group off writes no revision of its requirements;
 * - D7: baseline, adopt(), the four drifts (a change of the scope of a group drifts its requirements too), the change
 *   guard (refused or not evaluable: nothing written, baseline included), a failure of the store after the row and the
 *   baseline rolls everything back;
 * - D8: a database without the migration is refused with a message that points to the header of the DDL, step by
 *   step; the SQL of PdoRuleCatalog::findDocumentRules() is byte for byte the one of 2.16.0, before and after the
 *   migration, and it reads what the editor wrote; forCatalog() over a matrix with other table and column names;
 * - D9: random sequences of valid and invalid operations interleaved with changes outside the editor (updates by
 *   hand, raised versions, deleted and reloaded rows), on every store of the pool (memory and PDO over SQLite, and
 *   the three databases with ASPEC_PDO_*), against a model of the test with its own photo, hash, drift and grammar:
 *   every version has its photo, the hash matches the photo, findDrift() flags exactly the rows changed outside,
 *   refused operations write nothing, versions are consecutive, memory and PDO give the same transcript; the coverage
 *   guard: every implementation of IDocumentRequirementStore in src/ is in the pool, and every file of forward 067 is
 *   declared, imported, loaded and in the mutation scope;
 * - D10: examples 25.4 and 25.5 of docs/<language>/rule-engine/audited-document-matrix.md run as written, the same
 *   code in both languages.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Unit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class Module52_AuditedDocumentMatrixTest extends TestCase
{
    private const DDL = __DIR__ . '/../../resources/sql/rule_catalog.ansi.sql';

    private const PAGE = 'rule-engine/audited-document-matrix.md';

    /** Seeds of the property sequences (D9): fixed, registered in the forward. */
    private const SEEDS = [20261201, 20261202, 20261203];

    private const STEPS_MEMORY = 400;

    private const STEPS_DATABASE = 150;

    private const REASON = 'Approved by the compliance team';

    /** A value that must never reach a message. */
    private const SECRET = 'SECRET-VALUE-067-9c1e';

    /** The photo of the golden group (D6): the form is a contract, changing it is a MAJOR change. */
    private const GOLDEN_GROUP = '{"active":true,"code":"golden_docs","description":null,"scenario":"pf","scope":"contract","sort_order":3,"version":1}';

    private const GOLDEN_GROUP_HASH = 'sha256:ca3e50f25aed4564c8296bac87d362c787714882240bf371fdbcc1e9753c03ce';

    /** The photo of the golden requirement (D6). */
    private const GOLDEN_REQUIREMENT = '{"active":false,"alternative_set_code":"identidade","condition_expression":"tipo<>pj","document_type_code":"CNH/ç","group_code":"golden_docs","requirement_mode":"one_of_set","scenario":"pf","scope":"contract","sort_order":2,"version":1}';

    private const GOLDEN_REQUIREMENT_HASH = 'sha256:43d24e84cae5fbb05ac21e9786b251a161afecd3e64e44767cd1e79690be7fd7';

    /** Files of src/ born in forward 067 (the coverage guard). */
    public const NEW_FILES = [
        'Contracts/Engine/IDocumentRequirementStore',
        'Engine/DocumentRequirementChangeCandidate',
        'Engine/DocumentRequirementDrift',
        'Engine/DocumentRequirementEditor',
        'Engine/DocumentRequirementEntity',
        'Engine/DocumentRequirementKey',
        'Engine/DocumentRequirementRevision',
        'Engine/DocumentRequirementSnapshot',
        'Engine/Exceptions/DocumentRequirementChangeRefusedException',
        'Engine/Exceptions/DocumentRequirementDriftException',
        'Engine/Exceptions/DocumentRequirementNotFoundException',
        'Engine/InMemoryDocumentRequirementStore',
        'Engine/PdoDocumentRequirementStore',
    ];

    /** Groups of the sequences: code => [scope, scenario, sort_order]. */
    private const GROUPS = ['g_a' => ['contract', null, 0], 'g_b' => ['contract', 'pf', 1]];

    /** Requirements of the sequences: [group, document type, set, mode, condition, sort_order]. */
    private const REQUIREMENTS = [
        ['g_a', 'RG', null, 'all', null, 0],
        ['g_a', 'CPF', 'id', 'any', null, 1],
        ['g_a', 'CNH', 'id', 'any', 'kind=pf', 2],
        ['g_b', 'PROOF', null, 'all', null, 0],
        ['g_b', 'IR', 'inc', 'one_of_set', 'kind<>pj', 1],
    ];

    /** The grammar of the guard, written again by the test (DocumentLeafSpecification::GUARD_PATTERN). */
    private const GRAMMAR = '/^([a-zA-Z0-9_\-]+)\s*(<>|!=|=)\s*([a-zA-Z0-9_\-]+)$/';

    private const MODES = ['all', 'any', 'one_of_set', ' ANY ', 'One_Of_Set', 'bogus'];

    private const CONDITIONS = [null, '', '   ', 'kind=pf', ' kind <> pj ', 'a!=b', 'x=1', 'bad expr', 'kind=', 'LONG'];

    private const SORTS = [0, 1, 2, 5, '3', 99, 'x'];

    /** Descriptions of a group in the sequences: 'TBD' is refused by the guard, 'LONG' is 256 characters. */
    private const DESCRIPTIONS = [null, '', '   ', 'Identity documents', ' Docs ç ', 'TBD', 'LONG'];

    /** @var list<string> Messages of every exception the battery saw, checked for the secret */
    private array $messages = [];

    private int $tick = 0;

    /** @var array<string, int> Totals of the property sequences on memory, printed once */
    private array $totals = [];

    public function run(): void
    {
        $this->testKeyIsCanonical();
        $this->testSnapshotIsCanonicalAndStable();
        $this->testRevisionIntegrity();
        $this->testInputValidation();
        $this->testReasonFollowsTheRuleEditor();
        $this->testMemoryStoreDetails();
        $this->runContract('memória', fn(): array => $this->memoryEnvironment());

        $pool = $this->storePool();
        $this->testCoverageGuard($pool);
        $memoryTranscripts = [];
        foreach (self::SEEDS as $seed) {
            $memoryTranscripts[$seed] = $this->runSequence($pool['memória'][1](), $seed, self::STEPS_MEMORY, 'memória');
        }
        $refused = [];
        foreach ($this->totals as $name => $count) {
            if (str_starts_with($name, 'refused:')) {
                $refused[substr($name, 8)] = $count;
            }
        }
        ksort($refused);
        fwrite(STDOUT, sprintf(
            "    [067] propriedade em memória (%d sequências × %d passos): %d gravações, %d linhas de base, %d recusas (%s), %d mudanças por fora\n",
            count(self::SEEDS),
            self::STEPS_MEMORY,
            $this->totals['written'] ?? 0,
            $this->totals['baselines'] ?? 0,
            array_sum($refused),
            implode(', ', array_map(static fn(string $k, int $n): string => "{$k} {$n}", array_keys($refused), $refused)),
            $this->totals['outside'] ?? 0
        ));

        if (!extension_loaded('pdo_sqlite')) {
            fwrite(STDOUT, "    [AVISO] pdo_sqlite ausente; o Módulo 52 roda só a parte em memória.\n");
            $this->assertNoSecretInMessages();
            return;
        }

        $this->assertTrue(is_file(self::DDL), 'DDL de referência do catálogo deve existir');
        $this->testCatalogSqlIsThatOf2_16();
        $this->testCatalogVersionSeesTheMatrixChange();
        $this->runDatabase('sqlite', 'SQLite', fn(): PDO => self::sqliteEmpty(), $memoryTranscripts, [$pool['SQLite'][1], $pool['SQLite sem descrição'][1]]);
        $this->testConcurrencyOnSqliteFiles();
        $this->testExamplesAreTheSameInBothLanguages();
        $this->testExamplesRunAsWritten();

        foreach (['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $family => $label) {
            if (self::connectFromEnvironment($family) === null) {
                fwrite(STDOUT, "    [AVISO] ASPEC_PDO_" . strtoupper($family) . "_DSN não definido; Módulo 52 em {$label} pulado.\n");
                continue;
            }
            $connect = static fn(): PDO => self::connectFromEnvironment($family) ?? throw new RuntimeException('no connection');
            $this->runDatabase($family, $label, $connect, $memoryTranscripts, [
                fn(): array => self::pdoEnvironment($this->fresh($connect, true), true),
                fn(): array => self::pdoEnvironment($this->fresh($connect, false), false),
            ]);
            $this->testConcurrency($connect(), $connect(), $label);
        }

        $this->assertNoSecretInMessages();
    }

    // =====================================================================
    // D2: the natural key and its canonical text
    // =====================================================================

    private function testKeyIsCanonical(): void
    {
        $plain = new DocumentRequirementKey('rent_docs', 'RG');
        $this->assertEquals('["rent_docs","RG",null]', $plain->toString(), 'chave sem conjunto: null escrito');
        $this->assertEquals('["rent_docs","RG",""]', (new DocumentRequirementKey('rent_docs', 'RG', ''))->toString(), 'conjunto vazio diferente de null');
        $odd = new DocumentRequirementKey('g/ç', 'a"b\\c', 'set,1');
        $this->assertEquals('["g/ç","a\"b\\\\c","set,1"]', $odd->toString(), 'unicode e barra sem escape; aspas e barra invertida escapadas');
        foreach ([$plain, $odd, new DocumentRequirementKey('g', 'CPF', 'id'), new DocumentRequirementKey('g', 'RG', '')] as $key) {
            $back = DocumentRequirementKey::fromString($key->toString());
            $this->assertTrue($back->equals($key) && $back == $key, 'ida e volta: ' . $key->toString());
        }
        foreach (['["g","RG"]', '["g","RG",1]', '[ "g","RG",null]', '["g", "RG", null]', '{"a":1}', 'x', '["g","RG",null,1]', '[["g"],"RG",null]', '["g",null,null]', '', '["g\\u00e7","RG",null]', '"g"', '7', 'null', '[1,"RG",null]', '["g",["RG"],null]'] as $text) {
            $this->assertThrows(InvalidArgumentException::class, fn() => DocumentRequirementKey::fromString($text), 'texto não canônico recusado: ' . $text);
        }
        $this->assertFalse($plain->equals(new DocumentRequirementKey('rent_docs', 'RG', '')), 'null e vazio são chaves diferentes');
        $this->assertFalse($plain->equals(new DocumentRequirementKey('rent_docs', 'CPF')), 'outro tipo');
        $this->assertFalse($plain->equals(new DocumentRequirementKey('other', 'RG')), 'outro grupo');
        $this->assertEquals('Document requirement "RG" of group "rent_docs"', $plain->label(), 'rótulo sem conjunto');
        $this->assertEquals('Document requirement "CPF" of group "g" (alternative set "id")', (new DocumentRequirementKey('g', 'CPF', 'id'))->label(), 'rótulo com conjunto');
        $this->assertThrows(InvalidArgumentException::class, fn() => (new DocumentRequirementKey("g\xC3", 'RG'))->toString(), 'código que não é UTF-8');
        $this->assertTrue(DocumentRequirementKey::ofRow(['group_code' => 'g', 'document_type_code' => 'RG', 'alternative_set_code' => null])->equals(new DocumentRequirementKey('g', 'RG')), 'ofRow()');
        $this->assertTrue(DocumentRequirementKey::ofRow(['group_code' => 'g', 'document_type_code' => 'RG', 'alternative_set_code' => 7])->alternativeSetCode === '7', 'ofRow(): conjunto como texto');
        $this->assertEquals(400, DocumentRequirementKey::MAX_LENGTH, 'entity_key VARCHAR(400)');
        $this->assertEquals(self::oracleKey('g/ç', 'a"b\\c', 'set,1'), $odd->toString(), 'o oráculo do teste dá o mesmo texto');
    }

    // =====================================================================
    // D6: the canonical photo and its hash
    // =====================================================================

    private function testSnapshotIsCanonicalAndStable(): void
    {
        $store = new InMemoryDocumentRequirementStore();
        $store->putGroup(['code' => 'golden_docs', 'scope' => 'contract', 'scenario' => 'pf', 'sort_order' => '3']);
        $store->putRequirement(['group_code' => 'golden_docs', 'document_type_code' => 'CNH/ç', 'alternative_set_code' => 'identidade', 'requirement_mode' => ' One_Of_Set ', 'condition_expression' => 'tipo<>pj', 'sort_order' => 2, 'active' => 'N ']);
        $group = DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, $store->findGroup('golden_docs'));
        $requirement = DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Requirement, $store->findRequirement(new DocumentRequirementKey('golden_docs', 'CNH/ç', 'identidade')));
        $this->assertEquals(self::GOLDEN_GROUP, $group, 'foto do grupo dourado');
        $this->assertEquals(self::GOLDEN_REQUIREMENT, $requirement, 'foto da exigência dourada');
        $this->assertEquals([self::GOLDEN_GROUP_HASH, self::GOLDEN_REQUIREMENT_HASH], [RuleSnapshot::hash($group), RuleSnapshot::hash($requirement)], 'hashes dourados');
        $this->assertEquals('sha256:' . hash('sha256', self::GOLDEN_REQUIREMENT), self::GOLDEN_REQUIREMENT_HASH, 'o hash é o sha256 da foto');
        $this->assertEquals(['active', 'code', 'description', 'scenario', 'scope', 'sort_order', 'version'], DocumentRequirementSnapshot::GROUP_COLUMNS, 'colunas da foto do grupo, em ordem');
        $this->assertEquals(['active', 'alternative_set_code', 'condition_expression', 'document_type_code', 'group_code', 'requirement_mode', 'scenario', 'scope', 'sort_order', 'version'], DocumentRequirementSnapshot::REQUIREMENT_COLUMNS, 'colunas da foto da exigência, em ordem');
        $this->assertEquals(self::GOLDEN_GROUP, DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Group, self::GOLDEN_GROUP)), 'decode() é o inverso de encode()');
        $this->assertEquals('["golden_docs","CNH/ç","identidade"]', DocumentRequirementSnapshot::entityKey(DocumentRequirementEntity::Requirement, DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Requirement, self::GOLDEN_REQUIREMENT)), 'chave da exigência no histórico');
        $this->assertEquals('golden_docs', DocumentRequirementSnapshot::entityKey(DocumentRequirementEntity::Group, $store->findGroup('golden_docs')), 'chave do grupo no histórico');
        $definition = DocumentRequirementSnapshot::definition(DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Requirement, self::GOLDEN_REQUIREMENT));
        $this->assertTrue($definition == new DocumentRuleDefinition('golden_docs', 'CNH/ç', 'contract', DocumentRequirementMode::ONE_OF_SET, 'identidade', 'tipo<>pj', 2, false, 'pf'), 'definition(): a exigência como o catálogo a lê');

        // Stored values read strictly: a value that cannot be read names the row and the column, never the value
        $group = static fn(array $row): array => DocumentRequirementSnapshot::fromStoredGroup($row + ['code' => 'g', 'scope' => 'contract', 'version' => 1, 'active' => 'Y']);
        $requirement = static fn(array $row): array => DocumentRequirementSnapshot::fromStoredRequirement($row + ['group_code' => 'g', 'document_type_code' => 'RG', 'scope' => 'contract', 'version' => '1', 'active' => true]);
        $this->assertEquals([true, false, 0, 7, null], [$group(['active' => 'Y '])['active'], $group(['active' => false])['active'], $group([])['sort_order'], $group(['sort_order' => '7'])['sort_order'], $group(['description' => null])['description']], 'Y com espaços do CHAR(1), booleano, ordem padrão e em texto');
        $this->assertEquals(['all', 'all', 'any', 'one_of_set', 'any'], [$requirement([])['requirement_mode'], $requirement(['requirement_mode' => '  '])['requirement_mode'], $requirement(['requirement_mode' => ' ANY '])['requirement_mode'], $requirement(['requirement_mode' => DocumentRequirementMode::ONE_OF_SET])['requirement_mode'], $requirement(['requirement_mode' => 'Any'])['requirement_mode']], 'o modo como o catálogo o lê');
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'kind=pf');
        rewind($stream);
        $this->assertEquals('kind=pf', $requirement(['condition_expression' => $stream])['condition_expression'], 'texto vindo como recurso (LOB)');
        $this->assertEquals('', $group(['scenario' => ''])['scenario'], 'texto como gravado: cenário vazio fica vazio');
        $this->assertEquals([0, '5', '7'], [$requirement([])['sort_order'], $group(['scenario' => 5])['scenario'], $requirement(['alternative_set_code' => 7])['alternative_set_code']], 'ordem padrão da exigência; texto lido como número pelo driver volta como texto');
        foreach (['group_code' => '', 'document_type_code' => ''] as $column => $empty) {
            $e = $this->assertThrows(RuleCatalogStoreException::class, static fn() => $requirement([$column => $empty]), "exigência completa sem {$column}");
            $this->assertTrue(str_contains($e->getMessage(), 'no group code or no document type code'), "a mensagem diz o que falta ({$column}): " . $e->getMessage());
        }
        foreach ([
            'active' => static fn() => $group(['active' => self::SECRET]),
            'sort_order' => static fn() => $group(['sort_order' => self::SECRET]),
            'sort_order ' => static fn() => $group(['sort_order' => "7\n"]),
            'version' => static fn() => $group(['version' => 0]),
            'scope' => static fn() => DocumentRequirementSnapshot::fromStoredGroup(['code' => 'g', 'version' => 1, 'active' => 'Y']),
            'requirement_mode' => static fn() => $requirement(['requirement_mode' => self::SECRET]),
            'version ' => static fn() => $requirement(['version' => null]),
            'version  ' => static fn() => $requirement(['version' => '1.5']),
        ] as $column => $read) {
            $e = $this->assertThrows(RuleCatalogStoreException::class, $read, "valor ilegível em {$column}");
            $this->messages[] = $e->getMessage();
            $this->assertTrue(str_contains($e->getMessage(), 'column ' . trim($column)) && !str_contains($e->getMessage(), self::SECRET), "a mensagem nomeia a coluna {$column} e não o valor: " . $e->getMessage());
        }
        $this->assertEquals('["g","RG",null]', $this->assertThrows(RuleCatalogStoreException::class, static fn() => $requirement(['active' => 'X']))->getRuleCode(), 'getRuleCode() é a chave da exigência');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::fromStoredGroup(['scope' => 'c', 'version' => 1]), 'grupo sem código');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::fromStoredRequirement(['group_code' => 'g', 'document_type_code' => '', 'scope' => 'c', 'version' => 1]), 'exigência sem tipo');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::fromStoredRequirement(['group_code' => "g\xC3", 'document_type_code' => 'RG', 'scope' => 'c', 'version' => 1]), 'código que não é UTF-8');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Group, self::GOLDEN_REQUIREMENT), 'foto de exigência não é foto de grupo');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Group, '{"code":'), 'JSON inválido');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Group, '"text"'), 'não é objeto');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, ['code' => 'g']), 'coluna faltando');
        $this->assertThrows(RuleCatalogStoreException::class, static fn() => DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, ['scope' => "\xC3"] + DocumentRequirementSnapshot::decode(DocumentRequirementEntity::Group, self::GOLDEN_GROUP)), 'texto que não é UTF-8');
        $this->assertEquals(DocumentRequirementSnapshot::GROUP_COLUMNS, DocumentRequirementSnapshot::columns(DocumentRequirementEntity::Group), 'columns() do grupo');
        $this->assertEquals(DocumentRequirementSnapshot::REQUIREMENT_COLUMNS, DocumentRequirementSnapshot::columns(DocumentRequirementEntity::Requirement), 'columns() da exigência');
        $this->assertEquals(DocumentRequirementSnapshot::fromStoredGroup(['code' => 'g', 'scope' => 's', 'version' => 1, 'active' => 'Y']), DocumentRequirementSnapshot::fromStored(DocumentRequirementEntity::Group, ['code' => 'g', 'scope' => 's', 'version' => 1, 'active' => 'Y']), 'fromStored() do grupo');
    }

    private function testRevisionIntegrity(): void
    {
        $env = $this->memoryEnvironment();
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $key = new DocumentRequirementKey('rent_docs', 'CPF', 'identity');
        $revision = $editor->updateRequirement($key, ['sort_order' => 5], self::REASON, 7, 'job');
        $this->assertTrue($revision->isIntact(), 'revisão íntegra');
        $this->assertEquals([DocumentRequirementEntity::Requirement, '["rent_docs","CPF","identity"]', 2, RuleChangeKind::Update, ['sort_order'], self::REASON, 'job', '7'], [$revision->entity, $revision->entityKey, $revision->version, $revision->kind, $revision->changedFields, $revision->reason, $revision->origin, $revision->changedBy], 'campos da revisão');
        $this->assertTrue($revision->key()?->equals($key) === true && $revision->definition()?->getSortOrder() === 5, 'key() e definition()');
        $this->assertEquals(26, strlen((string) $revision->changeId), 'change_id é um ULID');
        $this->assertEquals('UTC', $revision->changedAt->getTimezone()->getName(), 'instante em UTC');
        $tamper = static fn(array $changes): DocumentRequirementRevision => new DocumentRequirementRevision(...($changes + [
            'entity' => $revision->entity, 'entityKey' => $revision->entityKey, 'version' => $revision->version, 'kind' => $revision->kind,
            'snapshot' => $revision->snapshot, 'snapshotHash' => $revision->snapshotHash, 'changedFields' => $revision->changedFields,
            'reason' => $revision->reason, 'origin' => $revision->origin, 'changedAt' => $revision->changedAt, 'changedBy' => $revision->changedBy,
        ]));
        $this->assertTrue($tamper([])->isIntact(), 'a cópia é íntegra');
        $edited = str_replace('"sort_order":5', '"sort_order":6', $revision->snapshot);
        $this->assertFalse($tamper(['snapshot' => $edited])->isIntact(), 'foto editada à mão');
        $this->assertTrue($tamper(['snapshot' => $edited, 'snapshotHash' => RuleSnapshot::hash($edited)])->isIntact(), 'foto e hash editados juntos: o hash não basta, mas a foto é desta versão');
        $this->assertFalse($tamper(['snapshotHash' => 'sha256:' . str_repeat('0', 64)])->isIntact(), 'hash editado');
        $this->assertFalse($tamper(['version' => 3])->isIntact(), 'foto de outra versão');
        $this->assertFalse($tamper(['entityKey' => '["rent_docs","CNH","identity"]'])->isIntact(), 'foto de outra exigência');
        $this->assertFalse($tamper(['entity' => DocumentRequirementEntity::Group])->isIntact(), 'foto de exigência lida como grupo');
        $this->assertFalse($tamper(['snapshot' => '{', 'snapshotHash' => RuleSnapshot::hash('{')])->isIntact(), 'foto que não é JSON');
        $group = $editor->setGroupActive('rent_docs', false, self::REASON);
        $this->assertTrue($group->key() === null && $group->definition() === null && $group->isIntact(), 'revisão de grupo: sem chave de exigência nem definição');
        $this->assertEquals(['active' => false, 'code' => 'rent_docs', 'description' => null, 'scenario' => null, 'scope' => 'contract', 'sort_order' => 0, 'version' => 2], $group->row(), 'row() do grupo');
        $this->assertThrows(InvalidArgumentException::class, fn() => $tamper(['entityKey' => 'not a key'])->key(), 'chave que não é canônica');
    }

    // =====================================================================
    // D3/D4: what the editor takes, and the messages
    // =====================================================================

    private function testInputValidation(): void
    {
        $env = $this->memoryEnvironment();
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $rg = new DocumentRequirementKey('rent_docs', 'RG');
        $cpf = new DocumentRequirementKey('rent_docs', 'CPF', 'identity');
        $expect = function (string $class, Closure $call, array $fragments, string $what) use ($env): void {
            $before = $this->fingerprint($env['store']);
            $e = $this->assertThrows($class, $call, $what);
            $this->messages[] = $e->getMessage();
            foreach ($fragments as $fragment) {
                $this->assertTrue(str_contains($e->getMessage(), $fragment), "{$what}: a mensagem cita \"{$fragment}\": " . $e->getMessage());
            }
            $this->assertEquals($before, $this->fingerprint($env['store']), "{$what}: nada gravado");
        };

        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['scope' => self::SECRET], self::REASON), ['Document requirement group "rent_docs"', 'column scope', 'adopt()'], 'escopo do grupo é identidade');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['code' => self::SECRET], self::REASON), ['column code'], 'código do grupo');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['scenario' => self::SECRET], self::REASON), ['column scenario'], 'cenário do grupo');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['active' => false], self::REASON), ['setGroupActive()', 'updateGroup()'], 'active pelo update');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['version' => 9], self::REASON), ['version is kept by the editor'], 'versão');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['description' => str_repeat('d', 250) . self::SECRET], self::REASON), ['column description is too long (at most 255 characters)'], 'descrição longa');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['description' => ['x']], self::REASON), ['column description needs a text in UTF-8 or null'], 'descrição que não é texto');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['description' => 'x'], self::REASON), ['column "description" is not changed by updateRequirement()'], 'a descrição é do grupo, não da exigência');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['color' => 1], self::REASON), ['column "color"'], 'coluna desconhecida');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => self::SECRET], self::REASON), ['column sort_order needs an integer'], 'ordem não inteira');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => 1.5], self::REASON), ['column sort_order'], 'ordem decimal');
        foreach (['x5', '5x', "5\n", '+5', ' 5'] as $text) {
            $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => $text], self::REASON), ['column sort_order needs an integer'], 'ordem em texto que não é só um inteiro: ' . json_encode($text));
        }
        foreach (['document_type_code', 'alternative_set_code', 'group_code', 'group_id', 'id', 'scope', 'scenario'] as $column) {
            $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, [$column => self::SECRET], self::REASON), ['Document requirement "CPF" of group "rent_docs" (alternative set "identity")', "column {$column}", 'migration'], "identidade da exigência: {$column}");
        }
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['active' => true], self::REASON), ['setRequirementActive()', 'updateRequirement()'], 'active pelo update da exigência');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['requirement_mode' => self::SECRET], self::REASON), ['column requirement_mode needs all, any or one_of_set'], 'modo desconhecido');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['requirement_mode' => 3], self::REASON), ['column requirement_mode'], 'modo não texto');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['condition_expression' => str_repeat('k', 256) . self::SECRET], self::REASON), ['column condition_expression is too long (at most 255 characters)'], 'condição longa');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['condition_expression' => 5], self::REASON), ['column condition_expression needs a text in UTF-8 or null'], 'condição não texto');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['condition_expression' => "kind=\xC3"], self::REASON), ['UTF-8'], 'condição que não é UTF-8');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['condition_expression' => self::SECRET . ' and more'], self::REASON), ['column condition_expression is not a guard the engine evaluates'], 'condição fora da gramática (dentro da transação)');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($rg, ['requirement_mode' => 'any'], self::REASON), ['needs an alternative_set_code'], 'modo any sem conjunto');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($rg, ['requirement_mode' => DocumentRequirementMode::ONE_OF_SET], self::REASON), ['needs an alternative_set_code'], 'modo one_of_set sem conjunto');
        $expect(InvalidRuleChangeReasonException::class, fn() => $editor->setGroupActive('rent_docs', false, " short \n "), ['at least 10 characters'], 'motivo curto');
        $expect(InvalidRuleChangeReasonException::class, fn() => $editor->updateRequirement($cpf, ['sort_order' => 3], str_repeat(self::SECRET, 60)), ['at most 1000 characters'], 'motivo longo');
        $expect(InvalidArgumentException::class, fn() => $editor->setGroupActive('rent_docs', false, self::REASON, null, '  '), ['origin of a change cannot be empty'], 'origem vazia');
        $expect(InvalidArgumentException::class, fn() => $editor->setGroupActive(' rent_docs', false, self::REASON), ['code of a document requirement group'], 'código com espaço');
        $expect(InvalidArgumentException::class, fn() => $editor->updateGroup('', ['sort_order' => 1], self::REASON), ['code of a document requirement group'], 'código vazio');
        $expect(InvalidArgumentException::class, fn() => $editor->adopt('', self::REASON), ['code of a document requirement group'], 'adopt() com código vazio');
        foreach ([new DocumentRequirementKey('', 'RG'), new DocumentRequirementKey('g', ' RG'), new DocumentRequirementKey('g', 'RG', ''), new DocumentRequirementKey('g', 'RG', 'set ')] as $bad) {
            $expect(InvalidArgumentException::class, fn() => $editor->setRequirementActive($bad, false, self::REASON), ['key of a document requirement'], 'chave inválida ' . $bad->toString());
        }
        $expect(InvalidArgumentException::class, fn() => $editor->adopt(new DocumentRequirementKey('g', ''), self::REASON), ['key of a document requirement'], 'adopt() com chave inválida');
        $expect(InvalidArgumentException::class, fn() => $editor->setRequirementActive(new DocumentRequirementKey(str_repeat('g', 200), str_repeat('t', 200)), false, self::REASON), ['longer than 400 characters'], 'chave longa demais');
        // The limit is in characters of the canonical text (VARCHAR(400)), not in bytes: 400 multibyte characters fit
        $this->assertEquals(400, mb_strlen((new DocumentRequirementKey(str_repeat('ç', 188), str_repeat('t', 200)))->toString()), 'a chave de fronteira tem 400 caracteres');
        $expect(DocumentRequirementNotFoundException::class, fn() => $editor->setRequirementActive(new DocumentRequirementKey(str_repeat('ç', 188), str_repeat('t', 200)), false, self::REASON), ['is not in the document matrix'], 'chave de 400 caracteres (588 bytes) cabe: procurada, não recusada');
        $expect(InvalidArgumentException::class, fn() => $editor->setRequirementActive(new DocumentRequirementKey(str_repeat('ç', 189), str_repeat('t', 200)), false, self::REASON), ['longer than 400 characters'], 'chave de 401 caracteres');
        $expect(InvalidArgumentException::class, fn() => $editor->history('rent_docs', 0), ['history limit must be at least 1'], 'limite do histórico');

        // Not found, and the state already requested
        $expect(DocumentRequirementNotFoundException::class, fn() => $editor->setGroupActive('nope', false, self::REASON), ['There is no document requirement group "nope"'], 'grupo inexistente');
        $expect(DocumentRequirementNotFoundException::class, fn() => $editor->updateRequirement(new DocumentRequirementKey('rent_docs', 'XX'), ['sort_order' => 1], self::REASON), ['Document requirement "XX" of group "rent_docs" is not in the document matrix'], 'exigência inexistente');
        $expect(DocumentRequirementNotFoundException::class, fn() => $editor->adopt(new DocumentRequirementKey('rent_docs', 'RG', 'other'), self::REASON), ['is not in the document matrix'], 'adopt() de exigência inexistente');
        $expect(DocumentRequirementNotFoundException::class, fn() => $editor->adopt('nope', self::REASON), ['nope'], 'adopt() de grupo inexistente');
        $expect(StaleRuleChangeException::class, fn() => $editor->setGroupActive('rent_docs', true, self::REASON), ['Document requirement group "rent_docs" is already active (version 1)'], 'grupo já ligado');
        $expect(StaleRuleChangeException::class, fn() => $editor->setRequirementActive($rg, true, self::REASON), ['Document requirement "RG" of group "rent_docs" is already active (version 1)'], 'exigência já ligada');
        $expect(StaleRuleChangeException::class, fn() => $editor->updateRequirement($cpf, ['requirement_mode' => ' ANY ', 'sort_order' => '1', 'condition_expression' => '   '], self::REASON), ['the change leaves the row as it is (version 1)'], 'mudança sem efeito: modo, ordem e condição vazia iguais aos atuais');
        $expect(StaleRuleChangeException::class, fn() => $editor->updateGroup('rent_docs', [], self::REASON), ['leaves the row as it is'], 'mudança vazia');
        $expect(StaleRuleChangeException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => 4], self::REASON, null, 'ui', 2), ['changed since it was read (version 2, now 1)'], 'versão esperada diferente');
        $this->assertEquals('["rent_docs","RG",null]', $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->setRequirementActive($rg, true, self::REASON))->getRuleCode(), 'getRuleCode() de Stale é a chave');
        $this->assertTrue($this->assertThrows(DocumentRequirementNotFoundException::class, fn() => $editor->setGroupActive('nope', true, self::REASON)) instanceof RuleCatalogEditorException, 'as exceções da matriz são do editor do catálogo');

        // The accepted values, canonical
        $v2 = $editor->updateRequirement($rg, ['condition_expression' => "  kind = pf\t", 'sort_order' => '-2'], self::REASON);
        $this->assertEquals(['kind = pf', -2, ['condition_expression', 'sort_order']], [$v2->row()['condition_expression'], $v2->row()['sort_order'], $v2->changedFields], 'condição aparada, ordem inteira, colunas em ordem alfabética');
        $v3 = $editor->updateRequirement($rg, ['condition_expression' => '   '], self::REASON);
        $this->assertTrue($v3->row()['condition_expression'] === null && $v3->changedFields === ['condition_expression'], 'condição vazia vira null');
        $v2cpf = $editor->updateRequirement($cpf, ['requirement_mode' => DocumentRequirementMode::ONE_OF_SET, 'condition_expression' => 'a!=b'], self::REASON);
        $this->assertEquals(['one_of_set', 'a!=b'], [$v2cpf->row()['requirement_mode'], $v2cpf->row()['condition_expression']], 'modo pela enum; condição com !=');
        $expect(InvalidArgumentException::class, fn() => $editor->updateRequirement($cpf, ['condition_expression' => 'k=' . str_repeat('ç', 253)], self::REASON), ['is not a guard the engine evaluates'], '255 caracteres (não bytes) passam do limite e chegam à gramática');
        $this->assertEquals(255, mb_strlen($editor->updateRequirement($cpf, ['condition_expression' => 'k=' . str_repeat('v', 253)], self::REASON)->row()['condition_expression']), '255 caracteres cabem');
        $this->assertThrows(InvalidArgumentException::class, fn() => new DocumentRequirementEditor($env['store'], null, 0), 'mínimo do motivo');
        $this->assertThrows(InvalidArgumentException::class, fn() => new DocumentRequirementEditor($env['store'], null, 20, 19), 'máximo abaixo do mínimo');
        $short = new DocumentRequirementEditor($env['store'], $this->clock(), 3, 5);
        $this->assertEquals('a b', $short->normalizeReason("  a \n  b "), 'limites próprios do motivo');
        $this->assertThrows(InvalidRuleChangeReasonException::class, fn() => $short->normalizeReason('abcdef'), 'acima do máximo próprio');
        $this->assertEquals('abcde', $short->normalizeReason('abcde'), 'o máximo próprio cabe');
        $this->assertEquals(['x', 'abcd'], [(new DocumentRequirementEditor($env['store'], null, 1))->normalizeReason(' x '), (new DocumentRequirementEditor($env['store'], null, 4, 4))->normalizeReason('abcd')], 'limites nas fronteiras: mínimo 1, mínimo igual ao máximo');
        $this->assertTrue($editor->getStore() === $env['store'] && $editor->getChangeGuard() === null, 'getStore() e sem guarda');
        $this->assertEquals([RuleCatalogEditor::ORIGIN_UI, RuleCatalogEditor::ORIGIN_MIGRATION, RuleCatalogEditor::ORIGIN_SCRIPT, 10, 1000, 50], [DocumentRequirementEditor::ORIGIN_UI, DocumentRequirementEditor::ORIGIN_MIGRATION, DocumentRequirementEditor::ORIGIN_SCRIPT, DocumentRequirementEditor::DEFAULT_REASON_MIN, DocumentRequirementEditor::DEFAULT_REASON_MAX, DocumentRequirementEditor::DEFAULT_HISTORY_LIMIT], 'as constantes do editor de regras');
        $this->assertEquals([['description', 'sort_order'], ['condition_expression', 'requirement_mode', 'sort_order'], 255, 255], [DocumentRequirementEditor::GROUP_COLUMNS, DocumentRequirementEditor::REQUIREMENT_COLUMNS, DocumentRequirementEditor::CONDITION_MAX_LENGTH, DocumentRequirementEditor::DESCRIPTION_MAX_LENGTH], 'colunas editáveis');
    }

    /** D1: the reason follows RuleCatalogEditor (and so the feature flags), compared on random reasons. */
    private function testReasonFollowsTheRuleEditor(): void
    {
        $random = new Randomizer(new Mt19937(20261201));
        $rules = new RuleCatalogEditor(new InMemoryRuleCatalogStore());
        $matrix = new DocumentRequirementEditor(new InMemoryDocumentRequirementStore());
        $alphabet = ['a', 'b', ' ', "\t", "\n", 'ç', 'Δ', '  ', "\u{00A0}", 'x'];
        for ($i = 0; $i < 600; $i++) {
            $reason = '';
            for ($j = $random->getInt(0, 1100); $j > 0; $j--) {
                $reason .= $alphabet[$random->getInt(0, count($alphabet) - 1)];
            }
            $this->assertEquals(self::normalized(fn() => $rules->normalizeReason($reason)), self::normalized(fn() => $matrix->normalizeReason($reason)), 'a mesma normalização do editor de regras');
        }
    }

    private static function normalized(Closure $normalize): string
    {
        try {
            return 'ok:' . $normalize();
        } catch (InvalidRuleChangeReasonException $e) {
            return 'refused:' . $e->getMessage();
        }
    }

    private function testMemoryStoreDetails(): void
    {
        $store = new InMemoryDocumentRequirementStore();
        $this->assertTrue($store->supportsGroupDescription() && $store->putGroup(['code' => 'd', 'scope' => 's', 'description' => ' Docs '])->findGroup('d')['description'] === ' Docs ', 'a memória guarda a descrição como veio (texto como gravado)');
        $this->assertThrows(InvalidArgumentException::class, fn() => $store->putGroup(['code' => 'g', 'scope' => 's', 'group_description' => 'd']), 'a coluna da foto é description');
        $store->removeGroup('d');
        $this->assertThrows(InvalidArgumentException::class, fn() => $store->putRequirement(['group_code' => 'g', 'document_type_code' => 'RG', 'scope' => 's']), 'a exigência não leva o escopo: vem do grupo');
        $this->assertThrows(InvalidArgumentException::class, fn() => $store->putRequirement(['group_code' => 'nope', 'document_type_code' => 'RG']), 'grupo inexistente (a chave estrangeira)');
        $store->putGroup(['code' => 'g', 'scope' => 's1']);
        $store->putRequirement(['group_code' => 'g', 'document_type_code' => 'RG']);
        $store->putRequirement(['group_code' => 'g', 'document_type_code' => 'RG', 'sort_order' => 4]);
        $this->assertCount(1, $store->findRequirements(), 'putRequirement() com a mesma chave substitui');
        $store->putGroup(['code' => 'g', 'scope' => 's2', 'scenario' => 'pf']);
        $this->assertEquals(['s2', 'pf', 4], [$store->findRequirement(new DocumentRequirementKey('g', 'RG'))['scope'], $store->findRequirement(new DocumentRequirementKey('g', 'RG'))['scenario'], $store->findRequirements()[0]['sort_order']], 'a exigência é lida com o escopo e o cenário atuais do grupo');
        $store->putGroup(['code' => 'h', 'scope' => 's']);
        $store->putRequirement(['group_code' => 'h', 'document_type_code' => 'RG']);
        $this->assertEquals([0, 0], [$store->findGroup('h')['sort_order'], $store->findRequirement(new DocumentRequirementKey('h', 'RG'))['sort_order']], 'ordem padrão 0 do grupo e da exigência, como o DEFAULT do DDL');
        $this->assertThrows(InvalidArgumentException::class, fn() => $store->putRequirement(['group_code' => 'h', 'document_type_code' => 'CPF', 'scope' => 's']), 'com o grupo existente, a exigência também não leva o escopo');
        $this->assertTrue($store->findRequirement(new DocumentRequirementKey('h', 'CPF')) === null, 'recusada, não gravada');
        $store->removeGroup('g');
        $this->assertEquals(['["h","RG",null]'], array_map(static fn(array $r): string => DocumentRequirementKey::ofRow($r)->toString(), $store->findRequirements()), 'removeGroup() em cascata');
        $this->assertTrue($store->findRequirement(new DocumentRequirementKey('g', 'RG')) === null && $store->findGroup('g') === null, 'grupo e exigências removidos');
        $store->removeRequirement(new DocumentRequirementKey('h', 'RG'));
        $this->assertEquals([], $store->findRequirements(), 'removeRequirement()');
        $this->assertFalse($store->compareAndSetGroup('nope', 1, ['sort_order' => 1]), 'CAS de grupo inexistente');
        $this->assertFalse($store->compareAndSetGroup('h', 2, ['sort_order' => 1]), 'CAS com outra versão');
        $this->assertTrue($store->compareAndSetGroup('h', 1, ['sort_order' => 1, 'code' => 'x', 'version' => 9]), 'CAS do grupo');
        $this->assertEquals(['h', 2, 1], [$store->findGroup('h')['code'], $store->findGroup('h')['version'], $store->findGroup('h')['sort_order']], 'o CAS não muda o código nem toma a versão dada');
        $this->assertFalse($store->compareAndSetRequirement(new DocumentRequirementKey('h', 'RG'), 1, ['sort_order' => 1]), 'CAS de exigência inexistente');
        $store->putRequirement(['group_code' => 'h', 'document_type_code' => 'RG']);
        $this->assertTrue($store->compareAndSetRequirement(new DocumentRequirementKey('h', 'RG'), 1, ['sort_order' => 3, 'document_type_code' => 'X', 'scope' => 'other']), 'CAS da exigência');
        $row = $store->findRequirement(new DocumentRequirementKey('h', 'RG'));
        $this->assertEquals(['RG', 's', 3, 2], [$row['document_type_code'], $row['scope'], $row['sort_order'], $row['version']], 'o CAS não muda a chave nem o escopo do grupo');
        $this->assertThrows(InvalidArgumentException::class, fn() => $store->history(null, null, 0), 'limite do histórico');
        $store->assertReady();

        // A manager given to the store: a unit of work of the application that fails rolls the matrix back with its own state
        $shared = new InMemoryTransactionManager();
        $joined = (new InMemoryDocumentRequirementStore($shared))->putGroup(['code' => 'g', 'scope' => 's']);
        $this->assertTrue($joined->getTransactionManager() === $shared, 'o store usa o gerenciador dado');
        $this->assertThrows(RuntimeException::class, static function () use ($shared, $joined): void {
            $shared->transactional(static function () use ($joined): void {
                (new DocumentRequirementEditor($joined))->setGroupActive('g', false, self::REASON);

                throw new RuntimeException('the unit of work of the application failed');
            });
        }, 'a unidade de trabalho da aplicação falha');
        $this->assertTrue($joined->findGroup('g')['active'] === true && $joined->history() === [], 'a matriz voltou com ela: a linha e o histórico');
    }

    // =====================================================================
    // The contract battery, on every store
    // =====================================================================

    /**
     * @param Closure(): array<string, mixed> $fresh A new environment over an empty matrix
     */
    private function runContract(string $label, Closure $fresh): void
    {
        $this->contractGolden($label, $fresh());
        $this->contractGroupWrites($label, $fresh());
        $this->contractRequirementWrites($label, $fresh());
        $this->contractBaselineAndAdopt($label, $fresh());
        $this->contractDrift($label, $fresh());
        $this->contractGuard($label, $fresh());
        $this->contractRollback($label, $fresh());
        $this->contractHistory($label, $fresh());
        $this->contractStoreDirect($label, $fresh());
        $this->contractDescription($label, $fresh());
    }

    /**
     * The description of a group: edited when the store keeps it (trimmed, empty as null, at most 255 characters, the
     * value never in a message), read by the catalog with COLUMNS_SINCE_2_17; refused with a clear message when the
     * store does not map it, the photo keeping a null description.
     */
    private function contractDescription(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $store = $env['store'];
        $editor = new DocumentRequirementEditor($store, $this->clock());
        $this->assertEquals($env['description'], $store->supportsGroupDescription(), "{$label}: supportsGroupDescription()");
        if (!$env['description']) {
            $before = $this->fingerprint($store);
            foreach ([self::SECRET, null] as $value) {
                $absent = $this->assertThrows(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['description' => $value, 'sort_order' => 5], self::REASON), "{$label}: descrição sem o mapa");
                $this->messages[] = $absent->getMessage();
                $this->assertTrue(str_contains($absent->getMessage(), 'Document requirement group "rent_docs": column description is not kept by this store') && str_contains($absent->getMessage(), 'COLUMNS_SINCE_2_17'), "{$label}: a mensagem diz que o mapa falta: " . $absent->getMessage());
            }
            $this->assertEquals($before, $this->fingerprint($store), "{$label}: nada gravado");
            $this->assertEquals(null, $editor->updateGroup('rent_docs', ['sort_order' => 5], self::REASON)->row()['description'], "{$label}: a foto fica com a descrição nula");
            if ($env['pdo'] !== null) {
                $this->assertFalse(isset($store->getColumns()['group_description']), "{$label}: sem group_description no mapa");
            }

            return;
        }
        $v2 = $editor->updateGroup('rent_docs', ['description' => "  Identity and income	"], self::REASON);
        $this->assertEquals([2, ['description'], 'Identity and income'], [$v2->version, $v2->changedFields, $v2->row()['description']], "{$label}: descrição aparada");
        $this->assertEquals([], $editor->history(DocumentRequirementEntity::Requirement), "{$label}: a descrição do grupo não grava revisão das exigências");
        $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->updateGroup('rent_docs', ['description' => 'Identity and income'], self::REASON), "{$label}: mesma descrição");
        $v3 = $editor->updateGroup('rent_docs', ['description' => '   '], self::REASON);
        $this->assertTrue($v3->row()['description'] === null && $v3->changedFields === ['description'], "{$label}: vazia vira null");
        $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->updateGroup('rent_docs', ['description' => null], self::REASON), "{$label}: já sem descrição");
        $this->assertEquals('ç' . str_repeat('d', 254), $editor->updateGroup('rent_docs', ['description' => 'ç' . str_repeat('d', 254)], self::REASON)->row()['description'], "{$label}: 255 caracteres cabem");
        $before = $this->fingerprint($store);
        $long = $this->assertThrows(InvalidArgumentException::class, fn() => $editor->updateGroup('rent_docs', ['description' => str_repeat('d', 250) . self::SECRET], self::REASON), "{$label}: 256 ou mais");
        $this->messages[] = $long->getMessage();
        $this->assertEquals($before, $this->fingerprint($store), "{$label}: nada gravado");
        $editor->updateGroup('rent_docs', ['description' => 'Identity documents'], self::REASON);
        ($env['tamperGroup'])('other_docs', 'description', 'By hand');
        $this->assertEquals(['group:other_docs:no_history:1:-', 'requirement:["other_docs","PROOF",null]:no_history:1:-', 'requirement:["rent_docs","CNH","identity"]:no_history:1:-', 'requirement:["rent_docs","CPF","identity"]:no_history:1:-', 'requirement:["rent_docs","RG",null]:no_history:1:-'], self::driftKeys($editor->findDrift()), "{$label}: as exigências não carregam a descrição do grupo");
        $editor->adopt(null, self::REASON);
        ($env['tamperGroup'])('other_docs', 'description', 'By hand again');
        $this->assertEquals(['group:other_docs:modified:1:1'], self::driftKeys($editor->findDrift()), "{$label}: descrição mudada à mão: só o grupo deriva");
        if ($env['pdo'] !== null) {
            $rules = (new PdoRuleCatalog($env['pdo'], columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))->findDocumentRules('contract');
            $this->assertEquals(['Identity documents'], array_values(array_unique(array_map(static fn(DocumentRuleDefinition $r): ?string => $r->getGroupDescription(), $rules))), "{$label}: o catálogo com COLUMNS_SINCE_2_17 lê a descrição que o editor gravou");
        }
    }

    private function contractGolden(string $label, array $env): void
    {
        ($env['seedGroup'])(['code' => 'golden_docs', 'scope' => 'contract', 'scenario' => 'pf', 'sort_order' => 3, 'active' => 'Y']);
        ($env['seedRequirement'])(['group_code' => 'golden_docs', 'document_type_code' => 'CNH/ç', 'alternative_set_code' => 'identidade', 'requirement_mode' => 'one_of_set', 'condition_expression' => 'tipo<>pj', 'sort_order' => 2, 'active' => 'N']);
        $store = $env['store'];
        $this->assertEquals(self::GOLDEN_GROUP, DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, $store->findGroup('golden_docs')), "{$label}: foto do grupo dourado");
        $this->assertEquals(self::GOLDEN_REQUIREMENT, DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Requirement, $store->findRequirement(new DocumentRequirementKey('golden_docs', 'CNH/ç', 'identidade'))), "{$label}: foto da exigência dourada");
        $adopted = (new DocumentRequirementEditor($store, $this->clock()))->adopt(null, self::REASON);
        $this->assertEquals([self::GOLDEN_GROUP_HASH, self::GOLDEN_REQUIREMENT_HASH], array_map(static fn(DocumentRequirementRevision $r): string => $r->snapshotHash, $adopted), "{$label}: os hashes das linhas de base");
    }

    private function contractGroupWrites(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $off = $editor->setGroupActive('rent_docs', false, "  Matrix   under review\n", 'ana', 'ui', 1);
        $this->assertEquals([2, RuleChangeKind::Deactivate, ['active'], 'Matrix under review', 'ana'], [$off->version, $off->kind, $off->changedFields, $off->reason, $off->changedBy], "{$label}: desligar o grupo é a versão 2");
        $this->assertEquals(['2:deactivate', '1:baseline'], self::versions($editor->history('rent_docs')), "{$label}: a linha de base antes da mudança");
        $this->assertEquals([], $editor->history(DocumentRequirementEntity::Requirement), "{$label}: desligar o grupo não grava revisão das exigências (D6)");
        $this->assertEquals(false, $env['store']->findGroup('rent_docs')['active'], "{$label}: a linha mudou");
        $this->assertEquals(1, $env['store']->findRequirement(new DocumentRequirementKey('rent_docs', 'RG'))['version'], "{$label}: as exigências ficam na versão delas");
        $already = $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->setGroupActive('rent_docs', false, self::REASON), "{$label}: já desligado");
        $this->assertTrue(str_contains($already->getMessage(), 'Document requirement group "rent_docs" is already inactive (version 2)'), "{$label}: a mensagem diz que já está desligado: " . $already->getMessage());
        $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => 4], self::REASON, null, 'ui', 1), "{$label}: tela velha");
        $sorted = $editor->updateGroup('rent_docs', ['sort_order' => '4'], self::REASON, 'bia', 'script', 2);
        $this->assertEquals([3, RuleChangeKind::Update, ['sort_order'], 'script'], [$sorted->version, $sorted->kind, $sorted->changedFields, $sorted->origin], "{$label}: ordem do grupo");
        $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => 4], self::REASON), "{$label}: mesma ordem");
        $on = $editor->setGroupActive('rent_docs', true, self::REASON);
        $this->assertEquals([4, RuleChangeKind::Activate], [$on->version, $on->kind], "{$label}: religar");
        $this->assertEquals(4, $editor->currentGroup('rent_docs')?->version, "{$label}: currentGroup()");
        $this->assertTrue($editor->currentGroup('other_docs') === null && $editor->findDrift('rent_docs') === [], "{$label}: sem histórico e sem deriva");
        if ($env['pdo'] !== null) {
            $catalog = new PdoRuleCatalog($env['pdo']);
            $editor->setGroupActive('rent_docs', false, self::REASON);
            $this->assertEquals([], $catalog->findDocumentRules('contract'), "{$label}: o catálogo não lê as exigências de um grupo desligado");
            $editor->setGroupActive('rent_docs', true, self::REASON);
            $this->assertCount(3, $catalog->findDocumentRules('contract'), "{$label}: religado, o catálogo lê de novo");
        }
    }

    private function contractRequirementWrites(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $rg = new DocumentRequirementKey('rent_docs', 'RG');
        $cnh = new DocumentRequirementKey('rent_docs', 'CNH', 'identity');
        $v2 = $editor->updateRequirement($rg, ['condition_expression' => ' person_type = individual '], self::REASON, 'ana');
        $this->assertEquals([2, ['condition_expression'], 'person_type = individual'], [$v2->version, $v2->changedFields, $v2->row()['condition_expression']], "{$label}: condição aparada");
        $this->assertEquals(['2:update', '1:baseline'], self::versions($editor->history($rg)), "{$label}: linha de base da exigência");
        $before = $this->fingerprint($env['store']);
        $this->assertThrows(InvalidArgumentException::class, fn() => $editor->updateRequirement($rg, ['requirement_mode' => 'any'], self::REASON), "{$label}: modo sem conjunto");
        $this->assertThrows(InvalidArgumentException::class, fn() => $editor->updateRequirement($cnh, ['condition_expression' => 'kind in (pf)'], self::REASON), "{$label}: gramática");
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: recusas sem rastro, nem linha de base");
        $mode = $editor->updateRequirement($cnh, ['requirement_mode' => 'one_of_set', 'sort_order' => 7], self::REASON);
        $this->assertEquals([2, ['requirement_mode', 'sort_order']], [$mode->version, $mode->changedFields], "{$label}: modo e ordem");
        $off = $editor->setRequirementActive($cnh, false, self::REASON, null, 'ui', 2);
        $this->assertEquals([3, RuleChangeKind::Deactivate, false], [$off->version, $off->kind, $off->definition()?->isActive()], "{$label}: desligar a exigência");
        $this->assertThrows(StaleRuleChangeException::class, fn() => $editor->setRequirementActive($cnh, false, self::REASON), "{$label}: já desligada");
        $this->assertThrows(DocumentRequirementNotFoundException::class, fn() => $editor->setRequirementActive(new DocumentRequirementKey('rent_docs', 'CNH'), false, self::REASON), "{$label}: o conjunto faz parte da chave");
        $this->assertEquals(3, $editor->currentRequirement($cnh)?->version, "{$label}: currentRequirement()");
        $this->assertEquals('person_type = individual', $editor->revision($rg, 2)?->definition()?->getConditionExpression(), "{$label}: revision() pela chave");
        if ($env['pdo'] !== null) {
            $rules = (new PdoRuleCatalog($env['pdo']))->findDocumentRules('contract');
            $this->assertEquals(['RG:person_type = individual', 'CPF:'], array_map(static fn(DocumentRuleDefinition $r): string => $r->getDocumentTypeCode() . ':' . $r->getConditionExpression(), $rules), "{$label}: o catálogo lê o que o editor gravou (CNH desligada)");
        }
        // A condition loaded by a script outside the grammar is checked only when the change gives a condition
        $old = new DocumentRequirementKey('rent_docs', 'OLD');
        ($env['seedRequirement'])(['group_code' => 'rent_docs', 'document_type_code' => 'OLD', 'requirement_mode' => 'all', 'condition_expression' => 'kind in (pf, pj)', 'sort_order' => 3, 'active' => 'Y']);
        $kept = $editor->updateRequirement($old, ['sort_order' => 4], self::REASON);
        $this->assertEquals([2, ['sort_order'], 'kind in (pf, pj)'], [$kept->version, $kept->changedFields, $kept->row()['condition_expression']], "{$label}: a ordem muda; a condição antiga fica como está");
        $this->assertThrows(InvalidArgumentException::class, fn() => $editor->updateRequirement($old, ['condition_expression' => 'kind in (pf)'], self::REASON), "{$label}: uma condição dada passa pela gramática");
    }

    private function contractBaselineAndAdopt(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $this->assertEquals([
            'group:other_docs:no_history:1:-',
            'group:rent_docs:no_history:1:-',
            'requirement:["other_docs","PROOF",null]:no_history:1:-',
            'requirement:["rent_docs","CNH","identity"]:no_history:1:-',
            'requirement:["rent_docs","CPF","identity"]:no_history:1:-',
            'requirement:["rent_docs","RG",null]:no_history:1:-',
        ], self::driftKeys($editor->findDrift()), "{$label}: antes de adotar, nada tem histórico");
        $one = $editor->adopt(new DocumentRequirementKey('rent_docs', 'RG'), self::REASON);
        $this->assertEquals(['requirement:["rent_docs","RG",null]@1:baseline'], self::revisionKeys($one), "{$label}: adopt() de uma exigência");
        $this->assertEquals(['group:rent_docs@1:baseline'], self::revisionKeys($editor->adopt('rent_docs', self::REASON)), "{$label}: adopt() de um grupo, sem as exigências");
        $all = $editor->adopt(null, self::REASON, 'mig');
        $this->assertEquals(['group:other_docs@1:baseline', 'requirement:["other_docs","PROOF",null]@1:baseline', 'requirement:["rent_docs","CNH","identity"]@1:baseline', 'requirement:["rent_docs","CPF","identity"]@1:baseline'], self::revisionKeys($all), "{$label}: adopt(null) grava só o que falta, grupos primeiro");
        $this->assertEquals(['migration', 'mig', 0], [$all[0]->origin, $all[0]->changedBy, count($all[0]->changedFields)], "{$label}: origem padrão migration");
        $this->assertEquals([], $editor->adopt(null, self::REASON), "{$label}: adotar de novo não grava nada");
        $this->assertEquals([], $editor->findDrift(), "{$label}: adotado, sem deriva");
        ($env['bumpRequirement'])(new DocumentRequirementKey('rent_docs', 'CPF', 'identity'));
        ($env['bumpGroup'])('rent_docs');
        $this->assertEquals(['group:rent_docs:version_ahead:2:1', 'requirement:["rent_docs","CPF","identity"]:version_ahead:2:1'], self::driftKeys($editor->findDrift()), "{$label}: versões levantadas por fora");
        $this->assertEquals(['group:rent_docs@2:baseline', 'requirement:["rent_docs","CPF","identity"]@2:baseline'], self::revisionKeys($editor->adopt(null, self::REASON)), "{$label}: adopt() grava a linha de base da versão nova");
        ($env['bumpRequirement'])(new DocumentRequirementKey('rent_docs', 'RG'));
        $v3 = $editor->updateRequirement(new DocumentRequirementKey('rent_docs', 'RG'), ['sort_order' => 8], self::REASON);
        $this->assertEquals(['3:update', '2:baseline', '1:baseline'], self::versions($editor->history(new DocumentRequirementKey('rent_docs', 'RG'))), "{$label}: a mudança grava a linha de base da versão levantada");
        $this->assertEquals(3, $v3->version, "{$label}: versão 3");
    }

    private function contractDrift(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $editor->adopt(null, self::REASON);
        $cpf = new DocumentRequirementKey('rent_docs', 'CPF', 'identity');
        ($env['tamperRequirement'])($cpf, 'sort_order', 9);
        $this->assertEquals(['requirement:["rent_docs","CPF","identity"]:modified:1:1'], self::driftKeys($editor->findDrift()), "{$label}: UPDATE à mão na exigência");
        $this->assertEquals(['requirement:["rent_docs","CPF","identity"]:modified:1:1'], self::driftKeys($editor->findDrift($cpf)), "{$label}: findDrift() de uma exigência");
        $before = $this->fingerprint($env['store']);
        $drift = $this->assertThrows(DocumentRequirementDriftException::class, fn() => $editor->setRequirementActive($cpf, false, self::REASON), "{$label}: linha modificada não muda");
        $this->assertEquals([DocumentRequirementEntity::Requirement, RuleDriftKind::Modified, 1, 1, '["rent_docs","CPF","identity"]'], [$drift->getDrift()->entity, $drift->getDrift()->kind, $drift->getDrift()->rowVersion, $drift->getDrift()->historyVersion, $drift->getRuleCode()], "{$label}: a deriva na exceção");
        $this->assertTrue($drift->getDrift()->key()?->equals($cpf) === true, "{$label}: key() da deriva");
        $this->messages[] = $drift->getMessage();
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: nada gravado");
        ($env['bumpRequirement'])($cpf);
        $this->assertEquals(3, $editor->setRequirementActive($cpf, false, self::REASON)->version, "{$label}: com a versão levantada, a mudança passa");
        // The scope of the group is in the photo of its requirements
        ($env['tamperGroup'])('rent_docs', 'scope', 'claim');
        $this->assertEquals([
            'group:rent_docs:modified:1:1',
            'requirement:["rent_docs","CNH","identity"]:modified:1:1',
            'requirement:["rent_docs","CPF","identity"]:modified:3:3',
            'requirement:["rent_docs","RG",null]:modified:1:1',
        ], self::driftKeys($editor->findDrift()), "{$label}: o escopo do grupo mudado à mão deriva o grupo e as exigências");
        ($env['tamperGroup'])('rent_docs', 'scope', 'contract');
        $this->assertEquals([], $editor->findDrift(), "{$label}: desfeito, sem deriva");
        ($env['tamperGroup'])('rent_docs', 'active', 'N');
        $this->assertEquals(['group:rent_docs:modified:1:1'], self::driftKeys($editor->findDrift()), "{$label}: desligar o grupo à mão não deriva as exigências");
        $this->assertThrows(DocumentRequirementDriftException::class, fn() => $editor->setGroupActive('rent_docs', true, self::REASON), "{$label}: grupo modificado não muda");
        $this->assertEquals(['group:rent_docs:modified:1:1'], self::driftKeys($editor->findDrift('rent_docs')), "{$label}: findDrift() de um grupo");
        // Deleted, and loaded again by script
        ($env['deleteRequirement'])(new DocumentRequirementKey('rent_docs', 'RG'));
        $this->assertEquals(['requirement:["rent_docs","RG",null]:deleted:-:1'], self::driftKeys($editor->findDrift(new DocumentRequirementKey('rent_docs', 'RG'))), "{$label}: apagada à mão");
        $this->assertThrows(DocumentRequirementNotFoundException::class, fn() => $editor->setRequirementActive(new DocumentRequirementKey('rent_docs', 'RG'), false, self::REASON), "{$label}: apagada não muda");
        ($env['seedRequirement'])(['group_code' => 'rent_docs', 'document_type_code' => 'RG', 'requirement_mode' => 'all', 'sort_order' => 0, 'active' => 'Y', 'version' => 1]);
        $this->assertEquals([], $editor->findDrift(new DocumentRequirementKey('rent_docs', 'RG')), "{$label}: recarregada por script igual à foto da versão 1: sem deriva (a identidade é a chave, não o id)");
        ($env['deleteGroup'])('rent_docs');
        $this->assertEquals([
            'group:rent_docs:deleted:-:1',
            'requirement:["rent_docs","CNH","identity"]:deleted:-:1',
            'requirement:["rent_docs","CPF","identity"]:deleted:-:3',
            'requirement:["rent_docs","RG",null]:deleted:-:1',
        ], self::driftKeys($editor->findDrift()), "{$label}: o grupo apagado leva as exigências");
        $this->assertEquals([], $editor->findDrift(new DocumentRequirementKey('nope', 'X')), "{$label}: chave sem linha nem histórico");
    }

    private function contractGuard(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $seen = [];
        $guard = new CountingSpecification(static function (mixed $candidate) use (&$seen): bool {
            $seen[] = $candidate;

            return !($candidate instanceof DocumentRequirementChangeCandidate) || $candidate->after['sort_order'] !== 99;
        });
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $guarded = $editor->withChangeGuard($guard);
        $this->assertTrue($editor->getChangeGuard() === null && $guarded->getChangeGuard() === $guard, "{$label}: withChangeGuard() devolve uma cópia");
        $cpf = new DocumentRequirementKey('rent_docs', 'CPF', 'identity');
        $before = $this->fingerprint($env['store']);
        $refused = $this->assertThrows(DocumentRequirementChangeRefusedException::class, fn() => $guarded->updateRequirement($cpf, ['sort_order' => 99], self::REASON, 42, 'ui'), "{$label}: guarda recusa");
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: recusada, nada gravado (nem a linha de base)");
        $this->messages[] = $refused->getMessage();
        $this->assertTrue(str_contains($refused->getMessage(), 'Document requirement "CPF" of group "rent_docs" (alternative set "identity") (version 1 to 2) was refused by the change guard'), "{$label}: mensagem da recusa: " . $refused->getMessage());
        $candidate = $refused->getCandidate();
        $this->assertEquals(
            [DocumentRequirementEntity::Requirement, RuleChangeKind::Update, '["rent_docs","CPF","identity"]', 1, 2, ['sort_order'], 42, 'ui', self::REASON, 1, 99, 'contract', 1, 2],
            [$candidate->entity, $candidate->kind, $candidate->entityKey, $candidate->fromVersion, $candidate->toVersion, $candidate->changedFields, $candidate->actor, $candidate->origin, $candidate->reason, $candidate->before['sort_order'], $candidate->after['sort_order'], $candidate->after['scope'], $candidate->before['version'], $candidate->after['version']],
            "{$label}: o candidato"
        );
        $this->assertTrue($candidate->key?->equals($cpf) === true && $candidate->afterDefinition()?->getSortOrder() === 99 && $refused->getResult()->isSatisfied === false, "{$label}: chave, definição e resultado do candidato");
        $group = $guarded->setGroupActive('rent_docs', false, self::REASON);
        $this->assertEquals(2, $group->version, "{$label}: guarda satisfeita grava");
        $last = end($seen);
        $this->assertTrue($last instanceof DocumentRequirementChangeCandidate && $last->key === null && $last->afterDefinition() === null && $last->after['active'] === false && $last->before['active'] === true, "{$label}: candidato de grupo");
        $throwing = new class extends AbstractSpecification {
            public function getType(): string
            {
                return 'mixed';
            }

            public function isSatisfiedBy(mixed $candidate): bool
            {
                return true;
            }

            public function evaluate(mixed $candidate): SpecificationResult
            {
                throw new RuntimeException('the guard broke: ' . Module52_AuditedDocumentMatrixTest::class);
            }
        };
        $before = $this->fingerprint($env['store']);
        $broken = $this->assertThrows(DocumentRequirementChangeRefusedException::class, fn() => $editor->withChangeGuard($throwing)->setRequirementActive($cpf, false, self::REASON), "{$label}: guarda que lança");
        $this->assertTrue($broken->getPrevious() instanceof RuntimeException && str_contains($broken->getMessage(), 'could not be evaluated') && $broken->getResult()->isError, "{$label}: recusa com a exceção anterior");
        $error = $this->assertThrows(DocumentRequirementChangeRefusedException::class, fn() => $editor->withChangeGuard(new CountingSpecification(static fn(): bool => throw new RuntimeException('inside')))->setRequirementActive($cpf, false, self::REASON), "{$label}: guarda com erro de avaliação");
        $this->assertTrue(str_contains($error->getMessage(), 'could not be evaluated'), "{$label}: resultado de erro");
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: nada gravado");
        $coded = $editor->withChangeGuard(Spec::specify(DocumentRequirementChangeCandidate::class)->must(static fn(DocumentRequirementChangeCandidate $c): bool => false, 'MATRIX_FROZEN', 'The matrix is frozen'));
        $frozen = $this->assertThrows(DocumentRequirementChangeRefusedException::class, fn() => $coded->setGroupActive('rent_docs', true, self::REASON), "{$label}: códigos da guarda");
        $this->assertEquals(['MATRIX_FROZEN'], $frozen->getResult()->getCodes(), "{$label}: getResult()");
        $this->assertTrue(str_ends_with($frozen->getMessage(), 'was refused by the change guard: MATRIX_FROZEN.'), "{$label}: a mensagem lista os códigos");
    }

    private function contractRollback(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $failing = new FailingDocumentRequirementStore($env['store']);
        $editor = new DocumentRequirementEditor($failing, $this->clock());
        $before = $this->fingerprint($env['store']);
        $this->assertThrows(RuntimeException::class, fn() => $editor->updateRequirement(new DocumentRequirementKey('rent_docs', 'RG'), ['sort_order' => 3], self::REASON), "{$label}: falha depois do CAS e da linha de base");
        $this->assertThrows(RuntimeException::class, fn() => $editor->setGroupActive('rent_docs', false, self::REASON), "{$label}: o mesmo no grupo");
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: tudo desfeito: a linha, a linha de base e o histórico");
        $failing->armed = false;
        $failing->vanishAfterNextChange();
        $gone = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->setGroupActive('rent_docs', false, self::REASON), "{$label}: a linha some depois da mudança");
        $this->assertTrue(str_contains($gone->getMessage(), 'disappeared after its change'), "{$label}: mensagem");
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: desfeito também");
        $failing = new FailingDocumentRequirementStore($env['store']);
        $failing->armed = false;
        $failing->vanishAfterNextChange();
        $this->assertThrows(RuleCatalogStoreException::class, fn() => (new DocumentRequirementEditor($failing, $this->clock()))->setRequirementActive(new DocumentRequirementKey('rent_docs', 'RG'), false, self::REASON), "{$label}: exigência que some");
        $this->assertEquals($before, $this->fingerprint($env['store']), "{$label}: desfeito");
    }

    private function contractHistory(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $rg = new DocumentRequirementKey('rent_docs', 'RG');
        $editor->setGroupActive('rent_docs', false, self::REASON);
        $editor->updateRequirement($rg, ['sort_order' => 1], self::REASON);
        $editor->setGroupActive('rent_docs', true, self::REASON);
        $editor->setRequirementActive($rg, false, self::REASON);
        $this->assertEquals(['requirement:["rent_docs","RG",null]@3:deactivate', 'group:rent_docs@3:activate', 'requirement:["rent_docs","RG",null]@2:update', 'requirement:["rent_docs","RG",null]@1:baseline', 'group:rent_docs@2:deactivate', 'group:rent_docs@1:baseline'], self::revisionKeys($editor->history()), "{$label}: a matriz inteira, mais recente primeiro");
        $this->assertEquals(['requirement:["rent_docs","RG",null]@3:deactivate', 'group:rent_docs@3:activate'], self::revisionKeys($editor->history(null, 2)), "{$label}: limite");
        $this->assertEquals(['3:activate', '2:deactivate', '1:baseline'], self::versions($editor->history(DocumentRequirementEntity::Group)), "{$label}: todos os grupos");
        $this->assertEquals(['3:activate', '2:deactivate', '1:baseline'], self::versions($editor->history('rent_docs')), "{$label}: um grupo, sem as exigências");
        $this->assertEquals(['3:deactivate', '2:update'], self::versions($editor->history($rg, 2)), "{$label}: uma exigência, com limite");
        $this->assertEquals([], $editor->history('other'), "{$label}: grupo sem histórico");
        $this->assertTrue($editor->revision('rent_docs', 9) === null && $editor->revision($rg, 1)?->kind === RuleChangeKind::Baseline, "{$label}: revision()");
        $this->assertTrue($editor->currentRequirement(new DocumentRequirementKey('rent_docs', 'CPF', 'identity')) === null, "{$label}: currentRequirement() sem histórico");
        foreach ($editor->history() as $revision) {
            $this->assertTrue($revision->isIntact() && self::revisionText($revision) === self::revisionText($editor->revision($revision->entity === DocumentRequirementEntity::Group ? $revision->entityKey : DocumentRequirementKey::fromString($revision->entityKey), $revision->version)), "{$label}: relida igual e íntegra");
        }
    }

    private function contractStoreDirect(string $label, array $env): void
    {
        $this->seedMatrix($env);
        $store = $env['store'];
        $store->assertReady();
        $this->assertEquals(['other_docs', 'rent_docs'], array_map(static fn(array $g): string => $g['code'], $store->findGroups()), "{$label}: grupos por código");
        $this->assertEquals(['["other_docs","PROOF",null]', '["rent_docs","CNH","identity"]', '["rent_docs","CPF","identity"]', '["rent_docs","RG",null]'], array_map(static fn(array $r): string => DocumentRequirementKey::ofRow($r)->toString(), $store->findRequirements()), "{$label}: exigências pela chave");
        $this->assertTrue($store->findGroup('nope') === null && $store->findRequirement(new DocumentRequirementKey('rent_docs', 'RG', 'x')) === null, "{$label}: ausentes");
        $this->assertFalse($store->compareAndSetGroup('rent_docs', 2, ['sort_order' => 1]), "{$label}: CAS com outra versão");
        $this->assertFalse($store->compareAndSetGroup('nope', 1, ['sort_order' => 1]), "{$label}: CAS sem linha");
        $this->assertFalse($store->compareAndSetRequirement(new DocumentRequirementKey('nope', 'RG'), 1, ['sort_order' => 1]), "{$label}: CAS de exigência sem linha");
        $this->assertFalse($store->compareAndSetRequirement(new DocumentRequirementKey('rent_docs', 'RG'), 3, ['sort_order' => 1]), "{$label}: CAS de exigência com outra versão");
        $this->assertTrue($store->compareAndSetRequirement(new DocumentRequirementKey('rent_docs', 'CPF', 'identity'), 1, ['active' => false, 'condition_expression' => 'a=b', 'requirement_mode' => 'one_of_set', 'sort_order' => 6]), "{$label}: CAS das quatro colunas");
        $row = $store->findRequirement(new DocumentRequirementKey('rent_docs', 'CPF', 'identity'));
        $this->assertEquals([false, 'a=b', 'one_of_set', 6, 2], [$row['active'], $row['condition_expression'], $row['requirement_mode'], $row['sort_order'], $row['version']], "{$label}: as quatro colunas e a versão");
        $this->assertTrue($store->compareAndSetGroup('rent_docs', 1, ['active' => false, 'sort_order' => 2]), "{$label}: CAS do grupo");
        $this->assertEquals([false, 2, 2], [$store->findGroup('rent_docs')['active'], $store->findGroup('rent_docs')['sort_order'], $store->findGroup('rent_docs')['version']], "{$label}: grupo");
        $revision = DocumentRequirementRevision::of(DocumentRequirementEntity::Group, $store->findGroup('rent_docs'), RuleChangeKind::Baseline, [], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:00.123456', new DateTimeZone('UTC')), null, '01JF0000000000000000000001');
        $this->assertTrue($store->appendRevision($revision), "{$label}: append");
        $this->assertFalse($store->appendRevision(DocumentRequirementRevision::of(DocumentRequirementEntity::Group, $store->findGroup('rent_docs'), RuleChangeKind::Update, ['sort_order'], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:01', new DateTimeZone('UTC')), 'x', '01JF0000000000000000000002')), "{$label}: mesma versão de novo: false");
        $requirement = DocumentRequirementRevision::of(DocumentRequirementEntity::Requirement, $row, RuleChangeKind::Update, ['sort_order'], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:00.123456', new DateTimeZone('UTC')), 'ana', '01JF0000000000000000000003');
        $this->assertTrue($store->appendRevision($requirement), "{$label}: append da exigência");
        $this->assertEquals(self::revisionText($revision), self::revisionText($store->findRevision(DocumentRequirementEntity::Group, 'rent_docs', 2)), "{$label}: findRevision() igual ao gravado");
        $this->assertTrue($store->findRevision(DocumentRequirementEntity::Requirement, 'rent_docs', 2) === null, "{$label}: o tipo da entidade faz parte da chave do histórico");
        $this->assertEquals(['rent_docs'], array_keys($store->lastRevisions(DocumentRequirementEntity::Group)), "{$label}: lastRevisions() do grupo");
        $this->assertEquals(['["rent_docs","CPF","identity"]'], array_keys($store->lastRevisions(DocumentRequirementEntity::Requirement)), "{$label}: lastRevisions() das exigências");
        $this->assertEquals([], $store->lastRevisions(DocumentRequirementEntity::Requirement, 'rent_docs'), "{$label}: lastRevisions() de uma chave");
        $this->assertEquals(['requirement:["rent_docs","CPF","identity"]@2:update', 'group:rent_docs@2:baseline'], self::revisionKeys($store->history()), "{$label}: mesmo instante: a maior chave do histórico primeiro");
        $this->assertTrue(self::revisionText($store->history(DocumentRequirementEntity::Requirement, '["rent_docs","CPF","identity"]')[0]) === self::revisionText($requirement), "{$label}: o histórico relê o que foi gravado");
        $zero = $this->assertThrows(InvalidArgumentException::class, fn() => $store->history(null, null, 0), "{$label}: limite");
        $this->assertTrue(str_contains($zero->getMessage(), 'The history limit must be at least 1, 0 given'), "{$label}: a mensagem do limite é a do store: " . $zero->getMessage());
        $this->assertTrue($store->getTransactionManager() === $store->getTransactionManager(), "{$label}: getTransactionManager()");

        // A version already in the history is refused inside a unit of work too, and the unit of work goes on
        $utc = new DateTimeZone('UTC');
        $again = DocumentRequirementRevision::of(DocumentRequirementEntity::Group, $store->findGroup('rent_docs'), RuleChangeKind::Update, ['sort_order'], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:02', $utc), 'y', '01JF0000000000000000000004');
        $this->assertFalse($store->getTransactionManager()->transactional(static fn(): bool => $store->appendRevision($again)), "{$label}: mesma versão dentro de uma unidade de trabalho: false");
        // lastRevisions() by key (strcmp), whatever the order the rows were appended in
        $other = $store->findGroup('other_docs');
        $this->assertTrue($store->appendRevision(DocumentRequirementRevision::of(DocumentRequirementEntity::Group, $other, RuleChangeKind::Baseline, [], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:03', $utc), null, '01JF0000000000000000000005')), "{$label}: append de outro grupo, depois");
        $this->assertTrue($store->appendRevision(DocumentRequirementRevision::of(DocumentRequirementEntity::Requirement, $store->findRequirement(new DocumentRequirementKey('other_docs', 'PROOF')), RuleChangeKind::Baseline, [], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:03', $utc), null, '01JF0000000000000000000006')), "{$label}: append de outra exigência, depois");
        // a code in upper case: strcmp puts it first, a case-insensitive or linguistic collation of the database would not
        $this->assertTrue($store->appendRevision(DocumentRequirementRevision::of(DocumentRequirementEntity::Group, ['code' => 'Zeta_docs'] + $other, RuleChangeKind::Baseline, [], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:03', $utc), null, '01JF0000000000000000000007')), "{$label}: append de um grupo com maiúscula");
        $this->assertEquals(['Zeta_docs', 'other_docs', 'rent_docs'], array_keys($store->lastRevisions(DocumentRequirementEntity::Group)), "{$label}: lastRevisions() dos grupos pela chave (strcmp)");
        $this->assertEquals(['["other_docs","PROOF",null]', '["rent_docs","CPF","identity"]'], array_keys($store->lastRevisions(DocumentRequirementEntity::Requirement)), "{$label}: lastRevisions() das exigências pela chave");
        // The default page of history() is 50 rows (the default of the contract); a page of 1 is a page
        for ($version = 2; $version <= 51; $version++) {
            $store->appendRevision(DocumentRequirementRevision::of(DocumentRequirementEntity::Group, ['version' => $version] + $other, RuleChangeKind::Baseline, [], self::REASON, 'ui', new DateTimeImmutable('2026-12-01 10:00:04', $utc), null, sprintf('01JG%022d', $version)));
        }
        $this->assertEquals([55, 50, 1, 51], [count($store->history(null, null, 100)), count($store->history()), count($store->history(null, null, 1)), count($store->history(DocumentRequirementEntity::Group, 'other_docs', 100))], "{$label}: 55 linhas; a página padrão é de 50; limite 1");
        $this->assertEquals('group:other_docs@51:baseline', self::revisionKeys($store->history(null, null, 1))[0], "{$label}: limite 1: a mais recente");
        // The compare-and-set writes the editable columns only, whatever else $changes carries
        $this->assertTrue($store->compareAndSetGroup('rent_docs', 2, ['sort_order' => 3, 'code' => 'hijacked']), "{$label}: CAS do grupo com uma coluna a mais");
        $this->assertEquals(['rent_docs', 3, 3], [$store->findGroup('rent_docs')['code'] ?? null, $store->findGroup('rent_docs')['version'] ?? null, $store->findGroup('rent_docs')['sort_order'] ?? null], "{$label}: o código do grupo não muda");
        $cpf = new DocumentRequirementKey('rent_docs', 'CPF', 'identity');
        $this->assertTrue($store->compareAndSetRequirement($cpf, 2, ['sort_order' => 7, 'document_type_code' => 'HIJACKED']), "{$label}: CAS da exigência com uma coluna da chave a mais");
        $this->assertEquals([7, 3], [$store->findRequirement($cpf)['sort_order'] ?? null, $store->findRequirement($cpf)['version'] ?? null], "{$label}: a chave da exigência não muda");
        // After the direct writes outside a unit of work, the editor writes through the same store (and connection)
        $this->assertEquals(2, (new DocumentRequirementEditor($store, $this->clock()))->setRequirementActive(new DocumentRequirementKey('rent_docs', 'RG'), false, self::REASON)->version, "{$label}: o editor grava depois das gravações diretas");
    }

    // =====================================================================
    // D9: random sequences against a model of the test
    // =====================================================================

    /**
     * The pool of the property: one environment factory per implementation of IDocumentRequirementStore in src/ (the
     * coverage guard checks that none is left out).
     *
     * The PDO store is in it twice: with the description of the group mapped (COLUMNS_SINCE_2_17) and without it.
     *
     * @return array<string, array{0: class-string, 1: Closure(): array<string, mixed>}>
     */
    private function storePool(): array
    {
        return [
            'memória' => [InMemoryDocumentRequirementStore::class, fn(): array => $this->memoryEnvironment()],
            'SQLite' => [PdoDocumentRequirementStore::class, fn(): array => self::pdoEnvironment($this->fresh(static fn(): PDO => self::sqliteEmpty(), true), true)],
            'SQLite sem descrição' => [PdoDocumentRequirementStore::class, fn(): array => self::pdoEnvironment($this->fresh(static fn(): PDO => self::sqliteEmpty(), false), false)],
        ];
    }

    /**
     * @param array<string, mixed> $env
     * @return list<string> The transcript: one line per step, compared between memory and every database
     */
    private function runSequence(array $env, int $seed, int $steps, string $label): array
    {
        $random = new Randomizer(new Mt19937($seed));
        $this->tick = 0;
        $store = $env['store'];
        $guard = Spec::specify(DocumentRequirementChangeCandidate::class)->must(
            static fn(DocumentRequirementChangeCandidate $c): bool => $c->after['sort_order'] !== 99 && ($c->after['description'] ?? null) !== 'TBD',
            'RESERVED',
            'Sort order 99 and the description TBD are reserved'
        );
        $editor = (new DocumentRequirementEditor($store, $this->clock()))->withChangeGuard($guard);
        $memory = $env['pdo'] === null;

        // The model: canonical rows (the requirement without the columns of its group) and the photos by version
        $groups = [];
        $requirements = [];
        $photos = ['group' => [], 'requirement' => []];
        foreach (self::GROUPS as $code => [$scope, $scenario, $sort]) {
            $groups[$code] = self::oracleGroup($code, $scope, $scenario, $sort);
            ($env['seedGroup'])(self::storedGroup($groups[$code]));
        }
        foreach (self::REQUIREMENTS as $r) {
            $requirements[self::oracleKey($r[0], $r[1], $r[2])] = self::oracleOwn(...$r);
            ($env['seedRequirement'])(self::storedRequirement($requirements[self::oracleKey($r[0], $r[1], $r[2])]));
        }
        // Rows that may be missing come up once in seven or eleven draws
        $groupPool = [...array_keys(self::GROUPS), ...array_keys(self::GROUPS), ...array_keys(self::GROUPS), 'g_x'];
        $keys = array_map(static fn(array $r): DocumentRequirementKey => new DocumentRequirementKey($r[0], $r[1], $r[2]), self::REQUIREMENTS);
        $keyPool = [...$keys, ...$keys, new DocumentRequirementKey('g_a', 'XX')];

        $transcript = [];
        for ($step = 0; $step < $steps; $step++) {
            $roll = $random->getInt(0, 99);
            if ($roll >= 80) {
                $transcript[] = $step . ' ' . $this->outsideChange($random, $env, $groups, $requirements, $photos);
                if ($memory) {
                    $this->totals['outside'] = ($this->totals['outside'] ?? 0) + 1;
                }
                $this->assertMatrixInvariants($editor, $store, $groups, $requirements, $photos, "{$label} semente {$seed} passo {$step} (por fora)", $step % 25 === 0);
                continue;
            }
            $reason = $random->getInt(0, 24) === 0 ? 'too short' : self::REASON;
            $versionMode = $random->getInt(0, 9);
            $versionDelta = $versionMode >= 8 ? self::pick($random, [-2, -1, 1, 2]) : 0;
            $op = $roll < 15 ? 'setGroupActive' : ($roll < 25 ? 'updateGroup' : ($roll < 45 ? 'setRequirementActive' : ($roll < 70 ? 'updateRequirement' : 'adopt')));
            $entity = str_contains($op, 'Group') ? 'group' : 'requirement';
            $code = self::pick($random, $groupPool);
            $key = self::pick($random, $keyPool);
            $target = $op === 'adopt' ? null : ($entity === 'group' ? $code : $key->toString());
            $current = $target === null ? null : ($entity === 'group' ? ($groups[$code] ?? null) : self::visible($requirements, $groups, $target));
            // null (half of the time), the version the screen read, or another one (one in five)
            $expectedVersion = $versionMode < 5 ? null : ($current['version'] ?? 1) + $versionDelta;
            $changes = [];
            $inputError = false;
            $canonical = [];
            $kind = RuleChangeKind::Update;
            $adoptOf = null;
            $call = null;

            switch ($op) {
                case 'setGroupActive':
                case 'setRequirementActive':
                    // Mostly the other state; the state already requested one time in four
                    $active = $current !== null && $random->getInt(0, 3) > 0 ? !$current['active'] : $random->getInt(0, 1) === 1;
                    $canonical = ['active' => $active];
                    $kind = $active ? RuleChangeKind::Activate : RuleChangeKind::Deactivate;
                    $call = $op === 'setGroupActive'
                        ? fn(): array => [$editor->setGroupActive($code, $active, $reason, 'seq', 'ui', $expectedVersion)]
                        : fn(): array => [$editor->setRequirementActive($key, $active, $reason, 'seq', 'ui', $expectedVersion)];
                    break;
                case 'updateGroup':
                    $changes = match ($random->getInt(0, 9)) {
                        0 => [self::pick($random, ['scope', 'active', 'code', 'version', 'color']) => 'v'],
                        1 => [],
                        2, 3 => ['description' => self::description(self::pick($random, self::DESCRIPTIONS))],
                        4 => ['description' => self::description(self::pick($random, self::DESCRIPTIONS)), 'sort_order' => self::pick($random, self::SORTS)],
                        default => ['sort_order' => self::pick($random, self::SORTS)],
                    };
                    [$inputError, $canonical] = self::oracleInput($changes, ['description', 'sort_order'], $env['description']);
                    $call = fn(): array => [$editor->updateGroup($code, $changes, $reason, 'seq', 'ui', $expectedVersion)];
                    break;
                case 'updateRequirement':
                    $roll2 = $random->getInt(0, 19);
                    if ($roll2 === 0) {
                        $changes = [self::pick($random, ['document_type_code', 'alternative_set_code', 'active', 'version', 'color', 'scope']) => 'v'];
                    } elseif ($roll2 > 1) {
                        for ($n = $random->getInt(1, 3); $n > 0; $n--) {
                            $column = self::pick($random, ['requirement_mode', 'condition_expression', 'sort_order', 'sort_order']);
                            $changes[$column] = match ($column) {
                                'requirement_mode' => $random->getInt(0, 7) === 0 ? DocumentRequirementMode::ONE_OF_SET : self::pick($random, self::MODES),
                                'condition_expression' => ($value = self::pick($random, self::CONDITIONS)) === 'LONG' ? 'kind=' . str_repeat('k', 251) : $value,
                                default => self::pick($random, self::SORTS),
                            };
                        }
                    }
                    [$inputError, $canonical] = self::oracleInput($changes, ['condition_expression', 'requirement_mode', 'sort_order'], $env['description']);
                    $call = fn(): array => [$editor->updateRequirement($key, $changes, $reason, 'seq', 'ui', $expectedVersion)];
                    break;
                default: // adopt
                    $adoptOf = match ($random->getInt(0, 2)) {
                        0 => null,
                        1 => $code,
                        default => $key,
                    };
                    $reason = self::REASON;
                    $call = fn(): array => $editor->adopt($adoptOf, $reason, 'seq');
            }

            // What the model expects, in the order of the editor: input, reason, existence, expected version, drift,
            // the checks of the row (D4), no-op, guard
            $expected = null;
            $baselines = [];
            $after = null;
            $changed = [];
            if ($op === 'adopt') {
                if ($adoptOf === null) {
                    foreach (self::sorted($groups) as $c => $row) {
                        if (in_array(self::drift($photos, 'group', $c, $row)[0] ?? null, ['no_history', 'version_ahead'], true)) {
                            $baselines[] = ['group', $c, $row];
                        }
                    }
                    foreach (self::sorted(self::visibleAll($requirements, $groups)) as $k => $row) {
                        if (in_array(self::drift($photos, 'requirement', $k, $row)[0] ?? null, ['no_history', 'version_ahead'], true)) {
                            $baselines[] = ['requirement', $k, $row];
                        }
                    }
                    $expected = RuleChangeKind::Baseline;
                } else {
                    $one = is_string($adoptOf) ? 'group' : 'requirement';
                    $k = is_string($adoptOf) ? $adoptOf : $adoptOf->toString();
                    $row = $one === 'group' ? ($groups[$k] ?? null) : self::visible($requirements, $groups, $k);
                    if ($row === null) {
                        $expected = DocumentRequirementNotFoundException::class;
                    } else {
                        $expected = RuleChangeKind::Baseline;
                        if (in_array(self::drift($photos, $one, $k, $row)[0] ?? null, ['no_history', 'version_ahead'], true)) {
                            $baselines[] = [$one, $k, $row];
                        }
                    }
                }
            } elseif ($inputError) {
                $expected = InvalidArgumentException::class;
            } elseif ($reason !== self::REASON) {
                $expected = InvalidRuleChangeReasonException::class;
            } elseif ($current === null) {
                $expected = DocumentRequirementNotFoundException::class;
            } elseif ($expectedVersion !== null && $expectedVersion !== $current['version']) {
                $expected = StaleRuleChangeException::class;
            } elseif ((self::drift($photos, $entity, $target, $current)[0] ?? null) === 'modified') {
                $expected = DocumentRequirementDriftException::class;
            } else {
                $after = ['version' => $current['version'] + 1] + $canonical + $current;
                ksort($after, SORT_STRING);
                $changed = array_values(array_filter(array_keys($after), static fn(string $c): bool => $c !== 'version' && $after[$c] !== $current[$c]));
                if ($entity === 'requirement' && array_key_exists('requirement_mode', $canonical) && $after['requirement_mode'] !== 'all' && ($after['alternative_set_code'] === null || trim($after['alternative_set_code']) === '')) {
                    $expected = InvalidArgumentException::class;
                } elseif ($entity === 'requirement' && array_key_exists('condition_expression', $canonical) && $after['condition_expression'] !== null && preg_match(self::GRAMMAR, $after['condition_expression']) !== 1) {
                    $expected = InvalidArgumentException::class;
                } elseif ($changed === []) {
                    $expected = StaleRuleChangeException::class;
                } elseif ($after['sort_order'] === 99 || ($after['description'] ?? null) === 'TBD') {
                    $expected = DocumentRequirementChangeRefusedException::class;
                } else {
                    $expected = $kind;
                    if (in_array(self::drift($photos, $entity, $target, $current)[0] ?? null, ['no_history', 'version_ahead'], true)) {
                        $baselines[] = [$entity, $target, $current];
                    }
                }
            }

            $where = sprintf('%s semente %d passo %d (%s %s)', $label, $seed, $step, $op, $target ?? ($adoptOf === null ? 'tudo' : (is_string($adoptOf) ? $adoptOf : $adoptOf->toString())));
            $fingerprint = $this->fingerprint($store);
            try {
                $revisions = $call();
                $outcome = null;
            } catch (Throwable $e) {
                $revisions = [];
                $outcome = $e;
                $this->messages[] = $e->getMessage();
            }
            if (is_string($expected)) {
                $this->assertTrue($outcome instanceof $expected, sprintf('%s: esperava %s, veio %s', $where, $expected, $outcome === null ? 'sucesso' : get_class($outcome) . ' ' . $outcome->getMessage()));
                $this->assertEquals($fingerprint, $this->fingerprint($store), "{$where}: recusada, nada gravado");
                $short = (new ReflectionClass($expected))->getShortName();
                $transcript[] = sprintf('%d %s %s %s', $step, $op, $target ?? '-', $short);
                if ($memory) {
                    $this->totals['refused:' . $short] = ($this->totals['refused:' . $short] ?? 0) + 1;
                }
            } else {
                $this->assertTrue($outcome === null, sprintf('%s: esperava sucesso, veio %s', $where, $outcome === null ? '' : get_class($outcome) . ' ' . $outcome->getMessage()));
                $expectedBaselines = array_map(static fn(array $b): string => $b[0] . ':' . $b[1] . '@' . $b[2]['version'] . ':baseline', $baselines);
                if ($expected === RuleChangeKind::Baseline) {
                    $this->assertEquals($expectedBaselines, self::revisionKeys($revisions), "{$where}: as linhas de base de adopt()");
                } else {
                    $this->assertCount(1, $revisions, "{$where}: uma revisão devolvida");
                    $written = [];
                    foreach ($baselines as [$e, $k, $row]) {
                        $written[] = $store->findRevision(DocumentRequirementEntity::from($e), $k, $row['version']);
                    }
                    $this->assertEquals($expectedBaselines, self::revisionKeys($written), "{$where}: a linha de base gravada antes da mudança");
                }
                foreach ($baselines as [$e, $k, $row]) {
                    $photos[$e][$k][$row['version']] = self::oracleSnapshot($row);
                }
                if ($expected !== RuleChangeKind::Baseline) {
                    $revision = $revisions[0];
                    $this->assertEquals([$entity, $target, $after['version'], $expected, $changed], [$revision->entity->value, $revision->entityKey, $revision->version, $revision->kind, $revision->changedFields], "{$where}: entidade, chave, versão de 1 em 1, tipo e colunas mudadas");
                    if ($entity === 'group') {
                        $groups[$code] = $after;
                    } else {
                        $requirements[$target] = array_intersect_key($after, $requirements[$target]);
                    }
                    $photos[$entity][$target][$after['version']] = self::oracleSnapshot($after);
                    if ($memory) {
                        $this->totals['written'] = ($this->totals['written'] ?? 0) + 1;
                    }
                }
                if ($memory) {
                    $this->totals['baselines'] = ($this->totals['baselines'] ?? 0) + count($baselines);
                }
                $transcript[] = sprintf('%d %s %s %s', $step, $op, $target ?? '-', implode(' ', array_map(static fn(DocumentRequirementRevision $r): string => sprintf('%s:%s@%d:%s:%s:%s', $r->entity->value, $r->entityKey, $r->version, $r->kind->value, substr($r->snapshotHash, 7, 16), $r->changedAt->format('Y-m-d H:i:s.u')), $revisions)));
            }
            foreach ($revisions as $written) {
                $reread = $editor->revision($written->entity === DocumentRequirementEntity::Group ? $written->entityKey : DocumentRequirementKey::fromString($written->entityKey), $written->version);
                $this->assertTrue($written->isIntact() && self::revisionText($written) === self::revisionText($reread), "{$where}: {$written->entityKey}@{$written->version} relida igual e íntegra");
            }
            $this->assertMatrixInvariants($editor, $store, $groups, $requirements, $photos, $where, $step % 25 === 0 || $step === $steps - 1);
        }
        // The whole history, in the order of its keys, without the ULIDs: the same in memory and in every database
        $all = $store->history(null, null, 100000);
        $lines = array_map(static fn(DocumentRequirementRevision $r): string => implode('|', [$r->entity->value, $r->entityKey, $r->version, $r->kind->value, $r->snapshotHash, implode(',', $r->changedFields), $r->reason, $r->origin, $r->changedAt->format('Y-m-d H:i:s.u e'), (string) $r->changedBy]), $all);
        sort($lines, SORT_STRING);
        $transcript[] = 'history ' . count($lines) . ' ' . sha1(implode("\n", $lines));

        return $transcript;
    }

    /**
     * One change outside the editor, on the store and on the model; the description of what was done.
     *
     * @param array<string, mixed> $env
     * @param array<string, array<string, mixed>> $groups
     * @param array<string, array<string, mixed>> $requirements
     * @param array{group: array<string, array<int, string>>, requirement: array<string, array<int, string>>} $photos
     */
    private function outsideChange(Randomizer $random, array $env, array &$groups, array &$requirements, array $photos): string
    {
        $kind = $random->getInt(0, 99);
        $missingRequirements = array_values(array_filter(self::REQUIREMENTS, static fn(array $r): bool => !isset($requirements[self::oracleKey($r[0], $r[1], $r[2])]) && isset($groups[$r[0]])));
        $missingGroups = array_values(array_diff(array_keys(self::GROUPS), array_keys($groups)));
        $spec = self::pick($random, self::REQUIREMENTS);
        $text = self::oracleKey($spec[0], $spec[1], $spec[2]);
        $key = new DocumentRequirementKey($spec[0], $spec[1], $spec[2]);
        $code = self::pick($random, array_keys(self::GROUPS));
        $visible = self::visible($requirements, $groups, $text);
        $mayBump = static fn(string $entity, string $k, array $row): bool => !isset($photos[$entity][$k]) || $row['version'] <= max(array_keys($photos[$entity][$k]));

        if ($kind < 22) {
            if ($visible === null) {
                return 'outside nada';
            }
            $column = self::pick($random, ['requirement_mode', 'condition_expression', 'sort_order', 'active']);
            $value = match ($column) {
                'requirement_mode' => self::pick($random, $spec[2] === null ? ['all'] : ['all', 'any', 'one_of_set']),
                'condition_expression' => self::pick($random, [null, 'kind=pj', 'a=b', 'kind=pf']),
                'sort_order' => self::pick($random, [0, 4, 99]),
                default => $random->getInt(0, 1) === 1,
            };
            // Half of the scripts go by the book: the change and a new version together
            $raise = $random->getInt(0, 1) === 1 && $mayBump('requirement', $text, $visible);
            $requirements[$text][$column] = $value;
            ($env['tamperRequirement'])($key, $column, $column === 'active' ? ($value ? 'Y' : 'N') : $value);
            if ($raise) {
                $requirements[$text]['version']++;
                ($env['bumpRequirement'])($key);
            }

            return "outside tamper {$text} {$column}" . ($raise ? ' +version' : '');
        }
        if ($kind < 34) {
            if (!isset($groups[$code])) {
                return 'outside nada';
            }
            $column = self::pick($random, ['sort_order', 'active', 'scope', 'description']);
            $value = match ($column) {
                'sort_order' => self::pick($random, [0, 2, 99]),
                'scope' => self::pick($random, ['contract', 'claim']),
                'description' => self::pick($random, [null, 'Proof of income', 'TBD']),
                default => $random->getInt(0, 1) === 1,
            };
            if ($column === 'description' && !$env['description']) {
                return 'outside nada'; // the table of a store without the description has no such column
            }
            $raise = $random->getInt(0, 1) === 1 && $mayBump('group', $code, $groups[$code]);
            $groups[$code][$column] = $value;
            ($env['tamperGroup'])($code, $column, $column === 'active' ? ($value ? 'Y' : 'N') : $value);
            if ($raise) {
                $groups[$code]['version']++;
                ($env['bumpGroup'])($code);
            }

            return "outside tamper {$code} {$column}" . ($raise ? ' +version' : '');
        }
        if ($kind < 54) {
            // The repair after findDrift(): the version of a row changed outside raised by hand (a drifting row
            // first, so that the sequence does not stall on rows the editor refuses)
            $candidates = [];
            foreach (self::REQUIREMENTS as $r) {
                $k = self::oracleKey($r[0], $r[1], $r[2]);
                $row = self::visible($requirements, $groups, $k);
                if ($row !== null && $mayBump('requirement', $k, $row)) {
                    $candidates[] = ['requirement', $k, $r, (self::drift($photos, 'requirement', $k, $row)[0] ?? null) === 'modified'];
                }
            }
            foreach (array_keys(self::GROUPS) as $c) {
                if (isset($groups[$c]) && $mayBump('group', $c, $groups[$c])) {
                    $candidates[] = ['group', $c, null, (self::drift($photos, 'group', $c, $groups[$c])[0] ?? null) === 'modified'];
                }
            }
            $drifting = array_values(array_filter($candidates, static fn(array $c): bool => $c[3]));
            if ($candidates === []) {
                return 'outside nada';
            }
            [$entity, $k, $r] = self::pick($random, $drifting !== [] ? $drifting : $candidates);
            if ($entity === 'group') {
                $groups[$k]['version']++;
                ($env['bumpGroup'])($k);
            } else {
                $requirements[$k]['version']++;
                ($env['bumpRequirement'])(new DocumentRequirementKey($r[0], $r[1], $r[2]));
            }

            return "outside bump {$entity} {$k}";
        }
        if ($kind < 59) {
            if ($visible === null) {
                return 'outside nada';
            }
            unset($requirements[$text]);
            ($env['deleteRequirement'])($key);

            return "outside delete {$text}";
        }
        if ($kind < 60) {
            if (!isset($groups[$code])) {
                return 'outside nada';
            }
            unset($groups[$code]);
            foreach ($requirements as $k => $row) {
                if ($row['group_code'] === $code) {
                    unset($requirements[$k]);
                }
            }
            ($env['deleteGroup'])($code);

            return "outside delete {$code}";
        }
        if ($kind < 85) {
            if ($missingRequirements === []) {
                return 'outside nada';
            }
            $spec = self::pick($random, $missingRequirements);
            $text = self::oracleKey($spec[0], $spec[1], $spec[2]);
            $requirements[$text] = self::oracleOwn(...$spec);
            ($env['seedRequirement'])(self::storedRequirement($requirements[$text]));

            return "outside reload {$text}";
        }
        if ($missingGroups === []) {
            return 'outside nada';
        }
        $code = self::pick($random, $missingGroups);
        [$scope, $scenario, $sort] = self::GROUPS[$code];
        $groups[$code] = self::oracleGroup($code, $scope, $scenario, $sort);
        ($env['seedGroup'])(self::storedGroup($groups[$code]));

        return "outside reload {$code}";
    }

    /**
     * The invariants of D9, checked against the model by the test's own photo, hash and drift.
     *
     * @param array<string, array<string, mixed>> $groups
     * @param array<string, array<string, mixed>> $requirements
     * @param array{group: array<string, array<int, string>>, requirement: array<string, array<int, string>>} $photos
     */
    private function assertMatrixInvariants(DocumentRequirementEditor $editor, IDocumentRequirementStore $store, array $groups, array $requirements, array $photos, string $where, bool $deep): void
    {
        $expectedDrift = ['group' => [], 'requirement' => []];
        $rows = ['group' => [], 'requirement' => []];
        foreach ([...array_keys(self::GROUPS), 'g_x'] as $code) {
            $row = $store->findGroup($code);
            $this->assertEquals(isset($groups[$code]) ? self::oracleSnapshot($groups[$code]) : null, $row === null ? null : DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, $row), "{$where}: a linha do grupo {$code} é a do modelo");
            $rows['group'][$code] = $groups[$code] ?? null;
        }
        foreach ([...self::REQUIREMENTS, ['g_a', 'XX', null]] as $spec) {
            $text = self::oracleKey($spec[0], $spec[1], $spec[2]);
            $row = $store->findRequirement(new DocumentRequirementKey($spec[0], $spec[1], $spec[2]));
            $model = self::visible($requirements, $groups, $text);
            $this->assertEquals($model === null ? null : self::oracleSnapshot($model), $row === null ? null : DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Requirement, $row), "{$where}: a linha de {$text} é a do modelo");
            $rows['requirement'][$text] = $model;
        }
        foreach ($rows as $entity => $byKey) {
            foreach ($byKey as $key => $row) {
                $drift = self::drift($photos, $entity, (string) $key, $row);
                if ($drift !== null) {
                    $expectedDrift[$entity][(string) $key] = sprintf('%s:%s:%s', $entity, $key, implode(':', $drift));
                }
            }
            ksort($expectedDrift[$entity], SORT_STRING);
        }
        $this->assertEquals([...array_values($expectedDrift['group']), ...array_values($expectedDrift['requirement'])], self::driftKeys($editor->findDrift()), "{$where}: findDrift() acusa exatamente as linhas mexidas por fora");

        $total = 0;
        foreach ($photos as $entity => $byKey) {
            foreach ($byKey as $key => $versions) {
                $key = (string) $key;
                $total += count($versions);
                $of = $entity === 'group' ? $key : DocumentRequirementKey::fromString($key);
                $current = $entity === 'group' ? $editor->currentGroup($key) : $editor->currentRequirement($of);
                $this->assertEquals(max(array_keys($versions)), $current?->version, "{$where}: a última revisão de {$key}");
                if (!$deep) {
                    continue;
                }
                $history = $editor->history($of, 1000);
                $numbers = array_map(static fn(DocumentRequirementRevision $r): int => $r->version, $history);
                $expectedNumbers = array_keys($versions);
                rsort($expectedNumbers);
                $this->assertEquals($expectedNumbers, $numbers, "{$where}: uma linha por versão de {$key}, decrescente");
                $this->assertEquals(range(max($numbers), min($numbers)), $numbers, "{$where}: versões de {$key} consecutivas, sem buraco");
                foreach ($history as $revision) {
                    $photo = $versions[$revision->version];
                    $this->assertTrue($revision->isIntact() && $revision->snapshot === $photo && $revision->snapshotHash === 'sha256:' . hash('sha256', $photo), "{$where}: {$key}@{$revision->version}: a foto do modelo e o hash dela");
                }
                if ($entity === 'requirement') {
                    $row = json_decode($versions[max($numbers)], true);
                    unset($row['version']);
                    $this->assertTrue($history[0]->definition() == DocumentRuleDefinition::fromArray($row), "{$where}: definition() de {$key}");
                }
            }
        }
        if ($deep) {
            $this->assertEquals($total, count($store->history(null, null, 100000)), "{$where}: nenhuma revisão além das fotos do modelo");
        }
    }

    // =====================================================================
    // Databases
    // =====================================================================

    /**
     * @param Closure(): PDO $connect A fresh connection to the database
     * @param array<int, list<string>> $memoryTranscripts
     * @param list<Closure(): array<string, mixed>> $environments Fresh environments over an empty matrix of that
     *                                                         database: with the description of the group mapped, and
     *                                                         without it
     */
    private function runDatabase(string $family, string $label, Closure $connect, array $memoryTranscripts, array $environments): void
    {
        $this->testReadinessAndMigration($connect(), $family);
        $this->testPdoStoreDetails($this->fresh($connect), $family);
        $this->testMappingTheDescriptionLater($this->fresh($connect), $family);
        foreach ($environments as $environment) {
            $variant = $environment()['description'] ? $label : "{$label} sem descrição";
            $this->runContract($variant, $environment);
            foreach (self::SEEDS as $seed) {
                $this->runDatabaseSequence($family, $variant, $environment(), $seed, $memoryTranscripts[$seed]);
            }
        }
    }

    /**
     * One property sequence on a database: the transcript equal to the one of memory when the store keeps the
     * description of a group (the model of the test checks the other one step by step), and the catalog reads exactly
     * what the store holds.
     *
     * @param array<string, mixed> $env
     * @param list<string> $memory
     */
    private function runDatabaseSequence(string $family, string $label, array $env, int $seed, array $memory): void
    {
        $steps = $family === 'sqlite' ? self::STEPS_MEMORY : self::STEPS_DATABASE;
        $transcript = $this->runSequence($env, $seed, $steps, $label);
        if ($env['description']) {
            $this->assertEquals(array_slice($memory, 0, $steps), array_slice($transcript, 0, $steps), "{$label}: transcrição da semente {$seed} igual à da memória");
            if ($steps === self::STEPS_MEMORY) {
                $this->assertEquals(end($memory), end($transcript), "{$label}: semente {$seed}: o histórico inteiro igual ao da memória");
            }
        }
        // The catalog reads exactly the rows of the store that are on, their group on too, with its description
        $catalog = new PdoRuleCatalog($env['pdo'], columns: $env['description'] ? PdoRuleCatalog::COLUMNS_SINCE_2_17 : []);
        $store = $env['store'];
        $read = [];
        foreach (['contract', 'claim'] as $scope) {
            foreach ($catalog->findDocumentRules($scope, 'pf') as $rule) {
                $read[self::oracleKey($rule->getGroupCode(), $rule->getDocumentTypeCode(), $rule->getAlternativeSetCode())] = $rule;
            }
        }
        $on = [];
        foreach ($store->findRequirements() as $row) {
            $group = $store->findGroup($row['group_code']);
            if ($row['active'] && $group['active'] && in_array($row['scope'], ['contract', 'claim'], true)) {
                unset($row['version']);
                $on[DocumentRequirementKey::ofRow($row)->toString()] = DocumentRuleDefinition::fromArray($row + ['group_description' => $group['description']]);
            }
        }
        ksort($read, SORT_STRING);
        ksort($on, SORT_STRING);
        $this->assertTrue($read == $on, "{$label}: semente {$seed}: o catálogo lê exatamente as exigências ligadas de grupos ligados, com a descrição (" . count($on) . ')');
        self::dropSchema($env['pdo']);
    }

    /**
     * D8: a database of the 2.16.0 DDL is refused with a clear message, step by step through the migration, and keeps
     * being read as before.
     */
    private function testReadinessAndMigration(PDO $pdo, string $family): void
    {
        self::dropSchema($pdo);
        self::loadDdl($pdo, (string) file_get_contents(self::DDL));
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope) VALUES (1, 'legacy', 'contract')");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code) VALUES (1, 1, 'RG')");
        $catalog = new PdoRuleCatalog($pdo);
        $editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $catalog));
        $missing = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->setGroupActive('legacy', false, self::REASON), "{$family}: sem a migração");
        $this->assertTrue(str_contains($missing->getMessage(), 'document requirement group table document_requirement_group has no column version') && str_contains($missing->getMessage(), 'migration 2.17.0 (forward 067) of the header of resources/sql/rule_catalog.ansi.sql'), "{$family}: a mensagem aponta o cabeçalho do DDL: " . $missing->getMessage());
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->findDrift(), "{$family}: leitura também recusada");
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->history(), "{$family}: histórico também");
        foreach ([
            'currentGroup()' => fn() => $editor->currentGroup('legacy'),
            'currentRequirement()' => fn() => $editor->currentRequirement(new DocumentRequirementKey('legacy', 'RG')),
            'revision()' => fn() => $editor->revision('legacy', 1),
            'history()' => fn() => $editor->history(new DocumentRequirementKey('legacy', 'RG')),
        ] as $read => $call) {
            $refused = $this->assertThrows(RuleCatalogStoreException::class, $call, "{$family}: {$read} sem a migração");
            $this->assertTrue(str_contains($refused->getMessage(), 'has no column version') && str_contains($refused->getMessage(), 'migration 2.17.0 (forward 067)'), "{$family}: {$read} aponta a migração, não uma falha no meio do caminho: " . $refused->getMessage());
        }
        $this->assertCount(1, $catalog->findDocumentRules('contract'), "{$family}: o catálogo de 2.16.0 continua lendo");
        if ($family === 'pgsql') {
            $pdo->beginTransaction();
            $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->adopt(null, self::REASON), 'pgsql: dentro de uma transação');
            $this->assertEquals(1, (int) $pdo->query('SELECT 1')->fetchColumn(), 'pgsql: a sonda falha sob savepoint, a transação continua utilizável');
            $pdo->rollBack();
        }
        [$group, $requirement, $create] = self::migration();
        $pdo->exec($group);
        $step = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->adopt(null, self::REASON), "{$family}: só o grupo migrado");
        $this->assertTrue(str_contains($step->getMessage(), 'document requirement requirement table document_requirement has no column version'), "{$family}: a mensagem cita a tabela das exigências: " . $step->getMessage());
        $pdo->exec($requirement);
        $this->assertEquals([1, 1], [(int) $pdo->query("SELECT version FROM document_requirement_group WHERE code = 'legacy'")->fetchColumn(), (int) $pdo->query('SELECT version FROM document_requirement WHERE id = 1')->fetchColumn()], "{$family}: linhas existentes na versão 1");
        $history = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->adopt(null, self::REASON), "{$family}: sem a tabela de histórico");
        $this->assertTrue(str_contains($history->getMessage(), 'history table document_requirement_change of the document matrix'), "{$family}: a mensagem cita a tabela de histórico");
        $this->assertThrows(\PDOException::class, fn() => $pdo->exec("UPDATE document_requirement_group SET version = 0 WHERE code = 'legacy'"), "{$family}: CHECK (version >= 1) do grupo");
        $this->assertThrows(\PDOException::class, fn() => $pdo->exec('UPDATE document_requirement SET version = 0 WHERE id = 1'), "{$family}: CHECK (version >= 1) da exigência");
        $pdo->exec($create);
        $pdo->exec($create); // idempotent
        $this->assertEquals(['group:legacy:no_history:1:-', 'requirement:["legacy","RG",null]:no_history:1:-'], self::driftKeys($editor->findDrift()), "{$family}: migradas, as linhas existentes não têm histórico");
        $this->assertEquals(2, $editor->updateRequirement(new DocumentRequirementKey('legacy', 'RG'), ['sort_order' => 3], self::REASON)->version, "{$family}: e o editor grava");
        $this->assertEquals(3, $catalog->findDocumentRules('contract')[0]->getSortOrder(), "{$family}: o catálogo lê o que o editor gravou");
        $this->assertThrows(\PDOException::class, fn() => $pdo->exec("INSERT INTO document_requirement_change (change_id, entity_kind, entity_key, version, change_kind, snapshot, snapshot_hash, reason, origin, changed_at) VALUES ('X', 'requirement', '[\"legacy\",\"RG\",null]', 2, 'update', '{}', 'h', 'r', 'ui', 't')"), "{$family}: UNIQUE (entity_kind, entity_key, version)");
        $this->assertThrows(\PDOException::class, fn() => $pdo->exec("INSERT INTO document_requirement_change (change_id, entity_kind, entity_key, version, change_kind, snapshot, snapshot_hash, reason, origin, changed_at) VALUES ('Y', 'requirement', 'k', 9, 'create', '{}', 'h', 'r', 'ui', 't')"), "{$family}: CHECK do tipo (sem create na matriz)");
        $this->assertThrows(\PDOException::class, fn() => $pdo->exec("INSERT INTO document_requirement_change (change_id, entity_kind, entity_key, version, change_kind, snapshot, snapshot_hash, reason, origin, changed_at) VALUES ('Z', 'rule', 'k', 9, 'update', '{}', 'h', 'r', 'ui', 't')"), "{$family}: CHECK da entidade");
        $pdo->exec("INSERT INTO document_requirement_change (change_id, entity_kind, entity_key, version, change_kind, snapshot, snapshot_hash, reason, origin, changed_at) VALUES ('W', 'group', 'legacy', 7, 'update', '{}', 'h', 'r', 'ui', 'not an instant')");
        $bad = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->currentGroup('legacy'), "{$family}: linha do histórico ilegível");
        $this->assertTrue(str_contains($bad->getMessage(), 'changed_at that is not an instant'), "{$family}: mensagem do instante");
        self::dropSchema($pdo);

        // The store refuses what it cannot map
        $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, 'bad schema'), 'schema');
        $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', ['history' => 'h']), 'papel desconhecido');
        $table = $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', ['change' => 'a b']), 'tabela');
        $this->assertTrue(str_contains($table->getMessage(), 'Document matrix table "a b" (role change)'), 'a mensagem nomeia a tabela recusada: ' . $table->getMessage());
        $unknown = $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', [], ['color' => 'c']), 'coluna desconhecida');
        $this->assertTrue(str_contains($unknown->getMessage(), 'Expected one of: ' . implode(', ', [...PdoDocumentRequirementStore::COLUMNS, ...PdoDocumentRequirementStore::OPTIONAL_COLUMNS]) . '.'), 'a mensagem lista as colunas do mapa: ' . $unknown->getMessage());
        $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', [], ['version' => null]), 'versão ausente');
        $real = $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', [], ['code' => 'a b']), 'coluna real');
        $this->assertTrue(str_contains($real->getMessage(), 'column "a b" (canonical code)'), 'a mensagem nomeia a coluna recusada: ' . $real->getMessage());
        $this->assertEquals(['codigo', 'versao'], [(new PdoDocumentRequirementStore($pdo, '', [], ['group_description' => null, 'code' => 'codigo', 'version' => 'versao']))->getColumns()['code'], (new PdoDocumentRequirementStore($pdo, '', [], ['group_description' => null, 'code' => 'codigo', 'version' => 'versao']))->getColumns()['version']], 'group_description nulo não encerra a leitura do mapa');
        $manager = new PdoTransactionManager($pdo);
        $this->assertTrue((new PdoDocumentRequirementStore($pdo, transactions: $manager))->getTransactionManager() === $manager && PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo), transactions: $manager)->getTransactionManager() === $manager, 'o store usa a unidade de trabalho dada');
        $store = new PdoDocumentRequirementStore($pdo, 'main', ['group' => 'grupos', 'change' => 'historico'], ['code' => 'codigo', 'version' => 'versao']);
        $this->assertEquals(['group' => 'main.grupos', 'requirement' => 'main.document_requirement', 'change' => 'main.historico'], $store->getTables(), 'tabelas qualificadas');
        $this->assertEquals(['codigo', 'versao', 'group_id'], [$store->getColumns()['code'], $store->getColumns()['version'], $store->getColumns()['group_id']], 'colunas mapeadas');
        $this->assertTrue($store->getPdo() === $pdo, 'conexão');
        $this->assertTrue(!$store->supportsGroupDescription() && !isset($store->getColumns()['group_description']), 'descrição ausente por padrão');
        $this->assertFalse((new PdoDocumentRequirementStore($pdo, '', [], ['group_description' => null]))->supportsGroupDescription(), 'group_description nulo = ausente');
        $this->assertEquals('descricao', (new PdoDocumentRequirementStore($pdo, '', [], ['group_description' => 'descricao']))->getColumns()['group_description'], 'descrição mapeada');
        $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', [], ['group_description' => 'a b']), 'descrição: identificador');
        $this->assertThrows(InvalidArgumentException::class, fn() => new PdoDocumentRequirementStore($pdo, '', [], ['description' => 'description']), 'a chave do mapa é group_description, como no catálogo');
        $this->assertEquals('description', PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))->getColumns()['group_description'], 'forCatalog(): a descrição do catálogo');
        $forCatalog = PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo, 'main', PdoRuleCatalog::legacyPortugueseTables(), PdoRuleCatalog::legacyPortugueseColumns() + ['version' => 'versao']), 'historico_matriz');
        $this->assertEquals(['group' => 'main.grupo_documento_obrigatorio', 'requirement' => 'main.grupo_documento_obrigatorio_tipo', 'change' => 'main.historico_matriz'], $forCatalog->getTables(), 'forCatalog(): schema e tabelas do catálogo');
        $this->assertEquals(['codigo', 'grupo_id', 'ordem', 'versao', 'active'], [$forCatalog->getColumns()['code'], $forCatalog->getColumns()['group_id'], $forCatalog->getColumns()['sort_order'], $forCatalog->getColumns()['version'], $forCatalog->getColumns()['active']], 'forCatalog(): o mapa único do catálogo, com a versão dele');
        $this->assertEquals('version', PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo))->getColumns()['version'], 'forCatalog(): catálogo sem versão mapeada');
        $this->assertThrows(InvalidArgumentException::class, fn() => PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo), 'a b'), 'forCatalog(): nome do histórico');
    }

    /**
     * The known effect of mapping the description of the group after the history exists: a group that already has a
     * description is not the photo of its version any more (findDrift(): modified, and the editor refuses to change it);
     * the way out, with the API there is: raise the version of those groups by hand, then adopt() writes their
     * baseline. Also: a store that maps the description over a table without the column is refused with a message that
     * points to the migration of forward 066.
     */
    private function testMappingTheDescriptionLater(PDO $pdo, string $family): void
    {
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope, description) VALUES (1, 'described', 'contract', 'Identity documents'), (2, 'plain', 'contract', NULL)");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code) VALUES (1, 1, 'RG'), (2, 2, 'CPF')");
        $before = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo)), $this->clock());
        $this->assertCount(4, $before->adopt(null, self::REASON), "{$family}: história escrita sem o mapa da descrição");
        $this->assertEquals(null, $before->currentGroup('described')?->row()['description'], "{$family}: a foto sem o mapa tem a descrição nula");
        $after = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17)), $this->clock());
        $this->assertEquals(['group:described:modified:1:1'], self::driftKeys($after->findDrift()), "{$family}: ligado o mapa, o grupo que já tinha descrição aparece como modificado; o sem descrição e as exigências não");
        $this->assertThrows(DocumentRequirementDriftException::class, fn() => $after->updateGroup('described', ['description' => 'Identity'], self::REASON), "{$family}: e o editor não o muda");
        $pdo->exec('UPDATE document_requirement_group SET version = version + 1 WHERE description IS NOT NULL'); // the way out: the version raised by hand
        $this->assertEquals(['group:described@2:baseline'], self::revisionKeys($after->adopt(null, self::REASON)), "{$family}: adopt() grava a linha de base com a descrição");
        $this->assertEquals([[], 'Identity documents'], [$after->findDrift(), $after->currentGroup('described')?->row()['description']], "{$family}: sem deriva, a foto com a descrição");
        $this->assertEquals(3, $after->updateGroup('described', ['description' => 'Identity'], self::REASON)->version, "{$family}: e o editor muda a descrição");
        self::resetSchema($pdo, false);
        $missing = $this->assertThrows(RuleCatalogStoreException::class, fn() => (new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_17))))->findDrift(), "{$family}: mapa sem a coluna");
        $this->assertTrue(str_contains($missing->getMessage(), 'has no column description') && str_contains($missing->getMessage(), 'migration 2.17.0 of the description of a group'), "{$family}: a mensagem aponta a migração do 066: " . $missing->getMessage());
        self::dropSchema($pdo);
    }

    /**
     * D1: the PDO store over a matrix of other names (the Portuguese tables of 1.6.x, read through the column map of
     * the catalog), the statements it runs, and the refusal of a key held by two rows.
     */
    private function testPdoStoreDetails(PDO $pdo, string $family): void
    {
        // Other names: the editor writes what the catalog with that map reads
        self::dropSchema($pdo);
        $pdo->exec('CREATE TABLE grupo_documento_obrigatorio (id BIGINT NOT NULL PRIMARY KEY, codigo VARCHAR(80) NOT NULL, escopo VARCHAR(40) NOT NULL, cenario VARCHAR(80), ordem INTEGER DEFAULT 0 NOT NULL, active CHAR(1) DEFAULT \'Y\' NOT NULL, versao INTEGER DEFAULT 1 NOT NULL, descricao VARCHAR(255))');
        $pdo->exec('CREATE TABLE grupo_documento_obrigatorio_tipo (id BIGINT NOT NULL PRIMARY KEY, grupo_id BIGINT NOT NULL, codigo_tipo_documento VARCHAR(50) NOT NULL, regra_obrigatoriedade VARCHAR(20) DEFAULT \'all\' NOT NULL, codigo_set_alternativas VARCHAR(40), condicional_expressao VARCHAR(255), ordem INTEGER DEFAULT 0 NOT NULL, active CHAR(1) DEFAULT \'Y\' NOT NULL, versao INTEGER DEFAULT 1 NOT NULL)');
        $pdo->exec(str_replace('document_requirement_change', 'historico_matriz', self::migration()[2]));
        $pdo->exec("INSERT INTO grupo_documento_obrigatorio (id, codigo, escopo) VALUES (10, 'docs_locacao', 'contrato')");
        $pdo->exec("INSERT INTO grupo_documento_obrigatorio_tipo (id, grupo_id, codigo_tipo_documento, regra_obrigatoriedade, codigo_set_alternativas) VALUES (20, 10, 'CPF', 'any', 'identidade'), (21, 10, 'RG', 'all', NULL)");
        $catalog = new PdoRuleCatalog($pdo, '', PdoRuleCatalog::legacyPortugueseTables(), PdoRuleCatalog::legacyPortugueseColumns() + ['version' => 'versao']);
        $editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $catalog, 'historico_matriz'), $this->clock());
        $editor->updateRequirement(new DocumentRequirementKey('docs_locacao', 'CPF', 'identidade'), ['condition_expression' => 'tipo=pf', 'requirement_mode' => 'one_of_set'], self::REASON);
        $editor->updateGroup('docs_locacao', ['sort_order' => 2], self::REASON);
        $rules = $catalog->findDocumentRules('contrato');
        $this->assertEquals(['CPF:one_of_set:tipo=pf', 'RG:all:'], array_map(static fn(DocumentRuleDefinition $r): string => $r->getDocumentTypeCode() . ':' . $r->getRequirementMode()->value . ':' . $r->getConditionExpression(), $rules), "{$family}: o catálogo com o mapa português lê o que o editor gravou");
        $this->assertEquals([2, 2, 1], [(int) $pdo->query("SELECT versao FROM grupo_documento_obrigatorio WHERE id = 10")->fetchColumn(), (int) $pdo->query('SELECT versao FROM grupo_documento_obrigatorio_tipo WHERE id = 20')->fetchColumn(), (int) $pdo->query('SELECT versao FROM grupo_documento_obrigatorio_tipo WHERE id = 21')->fetchColumn()], "{$family}: as versões nas colunas mapeadas");
        $this->assertEquals(4, (int) $pdo->query('SELECT COUNT(*) FROM historico_matriz')->fetchColumn(), "{$family}: duas linhas de base e duas mudanças no histórico de outro nome");
        // The description of the group under another real name (group_description => descricao)
        $described = new PdoRuleCatalog($pdo, '', PdoRuleCatalog::legacyPortugueseTables(), PdoRuleCatalog::legacyPortugueseColumns() + ['version' => 'versao', 'group_description' => 'descricao']);
        $pdo->exec("UPDATE grupo_documento_obrigatorio SET descricao = 'Documentos da locação', versao = versao + 1 WHERE id = 10");
        $named = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $described, 'historico_matriz'), $this->clock());
        $this->assertEquals('Documentos da locação', $named->getStore()->findGroup('docs_locacao')['description'], "{$family}: a descrição lida da coluna descricao");
        $this->assertEquals(['group:docs_locacao@3:baseline'], self::revisionKeys($named->adopt('docs_locacao', self::REASON)), "{$family}: a linha de base com a descrição");
        $renamed = $named->updateGroup('docs_locacao', ['description' => 'Locação'], self::REASON);
        $this->assertEquals([4, ['description'], 'Locação'], [$renamed->version, $renamed->changedFields, $renamed->row()['description']], "{$family}: o editor muda a descrição na coluna descricao");
        $this->assertEquals(['Locação'], array_values(array_unique(array_map(static fn(DocumentRuleDefinition $r): ?string => $r->getGroupDescription(), $described->findDocumentRules('contrato')))), "{$family}: o catálogo com o mesmo mapa lê a descrição gravada");
        foreach (['historico_matriz', 'grupo_documento_obrigatorio_tipo', 'grupo_documento_obrigatorio'] as $table) {
            $pdo->exec('DROP TABLE ' . $table);
        }

        // A key held by two rows (a NULL alternative set is not unique): refused, never written
        self::resetSchema($pdo);
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope) VALUES (1, 'dup', 'contract')");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code) VALUES (1, 1, 'RG'), (2, 1, 'RG'), (3, 1, 'CPF')");
        $editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo)), $this->clock());
        $dup = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->setRequirementActive(new DocumentRequirementKey('dup', 'RG'), false, self::REASON), "{$family}: chave duplicada");
        $this->assertTrue(str_contains($dup->getMessage(), 'Document requirement "RG" of group "dup" is not unique') && $dup->getRuleCode() === '["dup","RG",null]', "{$family}: a mensagem diz que a chave não é única");
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->findDrift(), "{$family}: findDrift() também recusa");
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->findDrift(new DocumentRequirementKey('dup', 'RG')), "{$family}: findDrift() da chave duplicada também");
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->getStore()->findRequirement(new DocumentRequirementKey('dup', 'RG')), "{$family}: findRequirement() direto também");
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->adopt(null, self::REASON), "{$family}: adopt() também");
        $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->getStore()->compareAndSetRequirement(new DocumentRequirementKey('dup', 'RG'), 1, ['sort_order' => 1]), "{$family}: o CAS direto também");
        $this->assertEquals(2, $editor->setRequirementActive(new DocumentRequirementKey('dup', 'CPF'), false, self::REASON)->version, "{$family}: as outras chaves seguem");
        $this->assertEquals([1, 1], array_map('intval', $pdo->query("SELECT version FROM document_requirement WHERE document_type_code = 'RG' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN)), "{$family}: nada gravado nas duplicadas");

        // A failed statement: the operation and the SQLSTATE, the driver message in the previous exception
        $pdo->exec('DROP TABLE document_requirement_change');
        $failed = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->currentGroup('dup'), "{$family}: tabela sumida depois da sonda");
        $this->assertTrue(str_contains($failed->getMessage(), 'could not read the history of the document matrix dup (SQLSTATE') && $failed->getPrevious() instanceof \PDOException && $failed->getSqlState() !== null, "{$family}: operação e SQLSTATE: " . $failed->getMessage());
        self::dropSchema($pdo);

        if ($family !== 'sqlite') {
            return;
        }
        // The statements: the probes run once, a change writes only its columns, the history is paginated
        $recording = new PdoRecordingPdo('sqlite::memory:');
        $recording->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::resetSchema($recording);
        $this->seedMatrix(self::pdoEnvironment($recording));
        $editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($recording, new PdoRuleCatalog($recording)), $this->clock());
        $editor->adopt(null, self::REASON);
        $recording->reset();
        $editor->updateGroup('rent_docs', ['sort_order' => 4], self::REASON);
        $editor->updateRequirement(new DocumentRequirementKey('rent_docs', 'RG'), ['condition_expression' => 'a=b'], self::REASON);
        $editor->history(null, 3);
        $this->assertCount(0, array_filter($recording->statements, static fn(string $sql): bool => str_contains($sql, 'WHERE 1 = 0')), 'as sondas não se repetem');
        $this->assertEquals([
            'UPDATE document_requirement_group SET sort_order = :v_sort_order, version = version + 1 WHERE code = :code AND version = :expected_version',
            'UPDATE document_requirement SET condition_expression = :v_condition_expression, version = version + 1 WHERE id = :id AND version = :expected_version',
        ], array_values(array_filter($recording->statements, static fn(string $sql): bool => str_starts_with($sql, 'UPDATE'))), 'a mudança grava só as colunas mudadas, por compare-and-set');
        $this->assertTrue(in_array('SELECT g.code AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.sort_order AS sort_order, t.active AS active, t.version AS version FROM document_requirement_group g INNER JOIN document_requirement t ON t.group_id = g.id WHERE g.code = :group_code AND t.document_type_code = :document_type_code AND t.alternative_set_code IS NULL', $recording->statements, true), 'a exigência lida pela chave, com o grupo (IS NULL sem conjunto)');
        $this->assertTrue(str_ends_with((string) end($recording->statements), 'ORDER BY changed_at DESC, change_id DESC LIMIT 3'), 'o histórico paginado no SQL');

        // A failed write is not the lost race: only SQLITE_BUSY answers Stale; any other failure is reported, with its SQLSTATE
        $pdo = self::sqliteEmpty();
        self::resetSchema($pdo);
        $env = self::pdoEnvironment($pdo, true);
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $pdo->exec("CREATE TRIGGER frozen_group BEFORE UPDATE ON document_requirement_group BEGIN SELECT RAISE(ABORT, 'the group is frozen'); END");
        $before = $this->fingerprint($env['store']);
        $frozen = $this->assertThrows(RuleCatalogStoreException::class, fn() => $editor->updateGroup('rent_docs', ['sort_order' => 5], self::REASON), 'UPDATE recusado pelo banco');
        $this->assertFalse($frozen instanceof StaleRuleChangeException, 'não é a corrida perdida');
        $this->assertTrue(str_contains($frozen->getMessage(), 'could not change the group rent_docs (SQLSTATE 23000)') && $frozen->getSqlState() === '23000' && $frozen->getPrevious() instanceof \PDOException, 'a operação e o SQLSTATE na mensagem: ' . $frozen->getMessage());
        $this->assertEquals($before, $this->fingerprint($env['store']), 'nada gravado');
        // An INSERT of the history that fails for a reason other than the key is reported, even for a version already there
        $baseline = $editor->adopt('other_docs', self::REASON)[0];
        $pdo->exec("CREATE TRIGGER broken_history BEFORE INSERT ON document_requirement_change BEGIN SELECT json('not json'); END");
        $broken = $this->assertThrows(RuleCatalogStoreException::class, fn() => $env['store']->appendRevision($baseline), 'INSERT do histórico com outra falha');
        $this->assertTrue(str_contains($broken->getMessage(), 'could not append to the history of the document matrix other_docs (SQLSTATE HY000)'), 'outra falha não vira "já existe": ' . $broken->getMessage());
        self::dropSchema($pdo);

        // A connection that gives the column names in upper case (PDO::ATTR_CASE, the default of Oracle and Firebird)
        $upper = self::sqliteEmpty();
        self::resetSchema($upper);
        $upper->setAttribute(PDO::ATTR_CASE, PDO::CASE_UPPER);
        $env = self::pdoEnvironment($upper, true);
        $this->seedMatrix($env);
        $editor = new DocumentRequirementEditor($env['store'], $this->clock());
        $this->assertCount(6, $editor->adopt(null, self::REASON), 'CASE_UPPER: adopt() lê as linhas');
        $this->assertEquals(2, $editor->updateRequirement(new DocumentRequirementKey('rent_docs', 'CPF', 'identity'), ['sort_order' => 9], self::REASON)->version, 'CASE_UPPER: o editor grava');
        $this->assertTrue($editor->findDrift() === [] && $editor->currentGroup('rent_docs')?->version === 1, 'CASE_UPPER: sem deriva, o histórico relido');
    }

    /**
     * D8: the SQL of PdoRuleCatalog::findDocumentRules() is byte for byte the one of 2.16.0, without and with the
     * migration 2.17.0, and its answers are the same.
     */
    private function testCatalogSqlIsThatOf2_16(): void
    {
        $pdo = new PdoRecordingPdo('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::loadDdl($pdo, (string) file_get_contents(self::DDL));
        $this->seedMatrix(self::pdoEnvironment($pdo));
        $select = 'SELECT g.code AS group_code, g.scope AS scope, g.scenario AS scenario, t.document_type_code AS document_type_code, t.requirement_mode AS requirement_mode, t.alternative_set_code AS alternative_set_code, t.condition_expression AS condition_expression, t.sort_order AS sort_order, t.active AS active FROM document_requirement_group g INNER JOIN document_requirement t ON t.group_id = g.id';
        $expected = [
            "{$select} WHERE g.active = 'Y' AND t.active = 'Y' AND g.scope = :scope AND (g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
            "{$select} WHERE g.active = 'Y' AND t.active = 'Y' AND g.scope = :scope AND (g.scenario = :scenario OR g.scenario IS NULL OR g.scenario = '') ORDER BY t.sort_order, g.sort_order, g.code, t.id",
        ];
        $read = function () use ($pdo): array {
            $pdo->reset();
            $answers = [];
            foreach ([new PdoRuleCatalog($pdo), new PdoRuleCatalog($pdo, columns: PdoRuleCatalog::COLUMNS_SINCE_2_13)] as $catalog) {
                $answers[] = $catalog->findDocumentRules('contract');
                $answers[] = $catalog->findDocumentRules('contract', 'pf');
            }

            return $answers;
        };
        $before = $read();
        $this->assertEquals([...$expected, ...$expected], $pdo->statements, 'SQL de findDocumentRules() da 2.16.0, com e sem o mapeamento da versão das regras');
        foreach (self::migration() as $statement) {
            $pdo->exec($statement);
        }
        $after = $read();
        $this->assertEquals([...$expected, ...$expected], $pdo->statements, 'o mesmo SQL depois da migração 2.17.0');
        $this->assertTrue($before == $after && count($before[0]) === 3 && count($before[1]) === 3, 'as mesmas respostas antes e depois da migração');
        $this->assertEquals(['id', 'code', 'scope', 'scenario', 'sort_order', 'active'], PdoRuleCatalog::GROUP_COLUMNS, 'colunas do grupo lidas pelo catálogo: as da 2.16.0');
        $this->assertEquals(['id', 'group_id', 'document_type_code', 'requirement_mode', 'alternative_set_code', 'condition_expression', 'sort_order', 'active'], PdoRuleCatalog::REQUIREMENT_COLUMNS, 'colunas da exigência lidas pelo catálogo: as da 2.16.0');
    }

    /**
     * The cache: a CachedRuleCatalog whose version reads the history of the matrix sees a change of the editor at
     * once; the counts of the three tables alone (forRuleCatalog()) do not (the measurement behind the documentation).
     */
    private function testCatalogVersionSeesTheMatrixChange(): void
    {
        if (!interface_exists(\Psr\SimpleCache\CacheInterface::class)) {
            return; // the CachedRuleCatalog half needs psr/simple-cache, a suggestion of the library (Module 43)
        }
        $pdo = self::sqliteEmpty();
        self::resetSchema($pdo);
        $this->seedMatrix(self::pdoEnvironment($pdo));
        $catalog = new PdoRuleCatalog($pdo);
        $editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $catalog), $this->clock());
        $withHistory = new PdoCatalogVersion($pdo, ['business_rule' => null, 'document_requirement_group' => null, 'document_requirement' => null, 'document_requirement_change' => 'change_id']);
        $cached = CachedRuleCatalog::decorate($catalog, new ArrayCache(), 3600, $withHistory);
        $counts = CachedRuleCatalog::decorate($catalog, new ArrayCache(), 3600, PdoCatalogVersion::forRuleCatalog($pdo, $catalog));
        $condition = static fn($cache): ?string => array_values(array_filter($cache->findDocumentRules('contract'), static fn(DocumentRuleDefinition $r): bool => $r->getDocumentTypeCode() === 'RG'))[0]->getConditionExpression();
        $this->assertTrue($condition($cached) === null && $condition($cached) === null && $condition($counts) === null, 'lido e relido pelo cache');
        $editor->updateRequirement(new DocumentRequirementKey('rent_docs', 'RG'), ['condition_expression' => 'kind=pf'], self::REASON);
        $this->assertEquals('kind=pf', $condition($cached), 'com o histórico da matriz na versão, o cache vê a mudança na hora');
        $this->assertEquals(null, $condition($counts), 'medido: só as contagens das três tabelas não veem a mudança de uma coluna');
    }

    // =====================================================================
    // D5: two connections changing the same row
    // =====================================================================

    private function testConcurrencyOnSqliteFiles(): void
    {
        $path = sys_get_temp_dir() . '/aspec067-' . bin2hex(random_bytes(4)) . '.sqlite';
        try {
            $first = new PDO('sqlite:' . $path);
            $first->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $first->exec('PRAGMA journal_mode = WAL');
            $second = new PDO('sqlite:' . $path);
            $second->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $second->setAttribute(PDO::ATTR_TIMEOUT, 2);
            $first->setAttribute(PDO::ATTR_TIMEOUT, 2);
            $this->testConcurrency($first, $second, 'sqlite (arquivo, WAL)');
        } finally {
            foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private function testConcurrency(PDO $first, PDO $second, string $label): void
    {
        self::resetSchema($first);
        $one = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($first, new PdoRuleCatalog($first)), $this->clock());
        $two = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($second, new PdoRuleCatalog($second)), $this->clock());
        $first->exec("INSERT INTO document_requirement_group (id, code, scope) VALUES (1, 'shared', 'contract'), (2, 'fresh', 'contract')");
        $first->exec("INSERT INTO document_requirement (id, group_id, document_type_code, requirement_mode, alternative_set_code) VALUES (1, 1, 'CPF', 'any', 'id'), (2, 2, 'RG', 'all', NULL)");
        $key = new DocumentRequirementKey('shared', 'CPF', 'id');

        // Two screens read version 1; the first to save wins, the other is told to reload
        $this->assertEquals(2, $one->updateRequirement($key, ['sort_order' => 2], self::REASON, 'ana', 'ui', 1)->version, "{$label}: a primeira tela grava");
        $this->assertThrows(StaleRuleChangeException::class, fn() => $two->updateRequirement($key, ['sort_order' => 3], self::REASON, 'bia', 'ui', 1), "{$label}: a segunda recebe Stale");
        $this->assertEquals(2, $one->updateGroup('shared', ['sort_order' => 2], self::REASON, 'ana', 'ui', 1)->version, "{$label}: o mesmo no grupo");
        $this->assertThrows(StaleRuleChangeException::class, fn() => $two->updateGroup('shared', ['sort_order' => 3], self::REASON, 'bia', 'ui', 1), "{$label}: Stale no grupo");

        // Inside the transaction: the other connection commits between the read and the compare-and-set of the first
        $race = $one->withChangeGuard(new CountingSpecification(static function () use ($two, $key): bool {
            $two->updateRequirement($key, ['sort_order' => 10], 'Committed by the other connection', 'bia');

            return true;
        }));
        $lost = $this->assertThrows(StaleRuleChangeException::class, fn() => $race->updateRequirement($key, ['sort_order' => 20], self::REASON, 'ana'), "{$label}: a perdedora da corrida recebe Stale");
        $this->assertEquals('Document requirement "CPF" of group "shared" (alternative set "id") changed since it was read (version 2): reload and try again.', $lost->getMessage(), "{$label}: mensagem da corrida perdida");
        $this->assertEquals(['3:update:bia:10', '2:update:ana:2', '1:baseline:ana:0'], array_map(static fn(DocumentRequirementRevision $r): string => $r->version . ':' . $r->kind->value . ':' . $r->changedBy . ':' . $r->row()['sort_order'], $one->history($key)), "{$label}: só a vencedora gravou; nunca as duas na mesma versão");
        $this->assertEquals(10, (int) $first->query('SELECT sort_order FROM document_requirement WHERE id = 1')->fetchColumn(), "{$label}: a linha é a da vencedora");

        // Rows without history: the loser writes no baseline either
        $race = $one->withChangeGuard(new CountingSpecification(static function () use ($two): bool {
            $two->setGroupActive('fresh', false, 'Committed by the other connection');

            return true;
        }));
        $this->assertThrows(StaleRuleChangeException::class, fn() => $race->updateGroup('fresh', ['sort_order' => 1], self::REASON), "{$label}: corrida na primeira mudança do grupo");
        $this->assertEquals(['2:deactivate', '1:baseline'], self::versions($one->history('fresh')), "{$label}: uma linha de base só, a da vencedora");
        $fresh = new DocumentRequirementKey('fresh', 'RG');
        $race = $one->withChangeGuard(new CountingSpecification(static function () use ($two, $fresh): bool {
            $two->setRequirementActive($fresh, false, 'Committed by the other connection');

            return true;
        }));
        $this->assertThrows(StaleRuleChangeException::class, fn() => $race->updateRequirement($fresh, ['sort_order' => 1], self::REASON), "{$label}: corrida na primeira mudança da exigência");
        $this->assertEquals(['2:deactivate', '1:baseline'], self::versions($one->history($fresh)), "{$label}: uma linha de base só");
        $this->assertTrue($one->findDrift() === [], "{$label}: sem deriva depois das corridas");

        // A history row appended outside a unit of work is committed at once, also after a version refused as already there
        $utc = new DateTimeZone('UTC');
        $storeOne = $one->getStore();
        $storeTwo = $two->getStore();
        $this->assertFalse($storeOne->appendRevision($one->currentGroup('shared')), "{$label}: a versão que já está no histórico, fora de uma transação");
        $direct = DocumentRequirementRevision::of(DocumentRequirementEntity::Group, ['version' => 40] + $storeOne->findGroup('shared'), RuleChangeKind::Update, ['sort_order'], self::REASON, 'script', new DateTimeImmutable('2026-12-01 11:00:00', $utc), null, '01JH0000000000000000000040');
        $this->assertTrue($storeOne->appendRevision($direct), "{$label}: append direto");
        $this->assertTrue($storeTwo->findRevision(DocumentRequirementEntity::Group, 'shared', 40) !== null, "{$label}: a outra conexão vê o append direto (gravado, não preso numa transação aberta)");
        if ($first->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            // The other connection appends the same version after the snapshot of the transaction of the first: the key
            // refuses the INSERT of the first, and the check sees the committed row (FOR UPDATE on MySQL/MariaDB, whose
            // REPEATABLE READ would hide it), so the answer is "already there", not a failure
            $raced = DocumentRequirementRevision::of(DocumentRequirementEntity::Group, ['version' => 50] + $storeOne->findGroup('fresh'), RuleChangeKind::Update, ['sort_order'], self::REASON, 'script', new DateTimeImmutable('2026-12-01 11:00:01', $utc), null, '01JH0000000000000000000050');
            $answer = $storeOne->getTransactionManager()->transactional(function () use ($storeOne, $storeTwo, $raced, $label): bool {
                $storeOne->findRevision(DocumentRequirementEntity::Group, 'fresh', 1); // the first read fixes the snapshot
                $this->assertTrue($storeTwo->appendRevision($raced), "{$label}: a outra conexão grava a versão e confirma");

                return $storeOne->appendRevision($raced);
            });
            $this->assertFalse($answer, "{$label}: a mesma versão gravada por outra conexão depois do snapshot: false");
        }
        self::dropSchema($first);
    }

    // =====================================================================
    // The coverage guard
    // =====================================================================

    /**
     * Every implementation of IDocumentRequirementStore in src/ is in the pool of the property, and every file of
     * forward 067 is declared here, imported, loaded, strict, versioned and in the mutation scope.
     *
     * @param array<string, array{0: class-string, 1: Closure}> $pool
     */
    private function testCoverageGuard(array $pool): void
    {
        $root = dirname(__DIR__, 2);
        $folder = $root . '/src';
        $source = (string) file_get_contents(__FILE__);
        $stores = [];
        $born = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $relative = substr($file->getPathname(), strlen($folder) + 1, -4);
            if (str_contains($code, 'forward 067')) {
                $born[] = $relative;
            }
            if (preg_match('/^(?:final\s+|abstract\s+|readonly\s+)*class\s+\w+[^{]*\bIDocumentRequirementStore\b/m', $code) === 1) {
                $class = 'Antevemus\\ASpecification\\' . str_replace('/', '\\', $relative);
                $this->assertTrue((new ReflectionClass($class))->implementsInterface(IDocumentRequirementStore::class), "{$class} implements the interface");
                $stores[] = $class;
            }
        }
        sort($stores);
        $inPool = array_values(array_unique(array_column($pool, 0)));
        sort($inPool);
        $this->assertEquals(['SQLite' => true, 'SQLite sem descrição' => false], array_map(static fn(array $entry): bool => $entry[1]()['description'], array_slice($pool, 1)), 'the PDO store runs with and without the description of the group');
        $this->assertEquals($stores, $inPool, 'every IDocumentRequirementStore of src/ runs the property (a new one left out fails)');
        sort($born);
        $declared = self::NEW_FILES;
        sort($declared);
        $this->assertEquals($declared, $born, 'every file of src/ that mentions forward 067 is declared here');
        $infection = (string) file_get_contents($root . '/infection.json5');
        preg_match_all('/^\s*"(~[^\n]*~)",?$/m', $infection, $excludes);
        $patterns = array_map(static fn(string $quoted): string => (string) json_decode('"' . $quoted . '"'), $excludes[1]);
        $this->assertTrue(count($patterns) >= 1, 'the excludes of infection.json5');
        foreach ($declared as $file) {
            $class = 'Antevemus\\ASpecification\\' . str_replace('/', '\\', $file);
            $code = (string) file_get_contents("{$folder}/{$file}.php");
            $this->assertTrue(str_contains($source, "\nuse {$class};\n"), "{$class} is imported by this module");
            $this->assertTrue(class_exists($class) || interface_exists($class) || enum_exists($class), "{$class} loads");
            $this->assertTrue(str_contains($code, 'declare(strict_types=1);') && str_contains($code, '@version    2.17.0') && str_contains($code, 'forward 067, D'), "{$file}: strict types, @version 2.17.0, and the docblock says the decision");
            foreach ($patterns as $pattern) {
                $this->assertTrue(preg_match($pattern, $file . '.php') === 0, "{$file}: in the mutation scope (not excluded by {$pattern})");
            }
        }
    }

    // =====================================================================
    // D10: examples 25.4 and 25.5 of the documentation
    // =====================================================================

    private function testExamplesAreTheSameInBothLanguages(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['25.4', '25.5'] as $number) {
            $english = ReadmeBlocks::of($root . '/docs/en/' . self::PAGE, $number);
            $portuguese = ReadmeBlocks::of($root . '/docs/pt-BR/' . self::PAGE, $number);
            $this->assertCount(1, $english, "um bloco PHP no exemplo {$number} (EN)");
            $this->assertCount(1, $portuguese, "um bloco PHP no exemplo {$number} (pt-BR)");
            $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), "exemplo {$number}: bloco igual fora os comentários");
        }
        $this->assertTrue(str_contains(ReadmeBlocks::of($root . '/docs/en/' . self::PAGE, '25.4')[0], '$editor = new DocumentRequirementEditor(PdoDocumentRequirementStore::forCatalog($pdo, $catalog));'), 'exemplo 25.4: o bloco é o executado abaixo');
        $this->assertTrue(str_contains(ReadmeBlocks::of($root . '/docs/en/' . self::PAGE, '25.5')[0], "\$pdo->exec(\"UPDATE document_requirement SET sort_order = 9 WHERE document_type_code = 'CPF'\");"), 'exemplo 25.5: o bloco é o executado abaixo');
    }

    private function testExamplesRunAsWritten(): void
    {
        $pdo = self::sqliteEmpty();
        self::resetSchema($pdo); // the tables of resources/sql/rule_catalog.ansi.sql, after the migration 2.17.0 of its header
        $pdo->exec("INSERT INTO document_requirement_group (id, code, scope) VALUES (1, 'rent_docs', 'contract')");
        $pdo->exec("INSERT INTO document_requirement (id, group_id, document_type_code, requirement_mode, alternative_set_code, sort_order) VALUES (1, 1, 'RG', 'all', NULL, 0), (2, 1, 'CPF', 'any', 'identity', 1), (3, 1, 'CNH', 'any', 'identity', 2)");

        // --- 25.4 ---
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
        // --- /25.4 ---

        $this->assertEquals([2, ['condition_expression'], null, '["rent_docs","RG",null]', 2, []], [$r1, $r2, $r3, $r4, $r5, $r6], 'exemplo 25.4');
        $this->assertEquals('Document requirement "RG" of group "rent_docs" changed since it was read (version 1, now 2): reload and try again.', $r7 ?? null, 'exemplo 25.4: a tela velha');

        // --- 25.5 ---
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
        // --- /25.5 ---

        $this->assertTrue(str_starts_with((string) $r1, 'Document requirement "RG" of group "rent_docs": a requirement_mode other than all needs an alternative_set_code'), 'exemplo 25.5: modo sem conjunto');
        $this->assertEquals([['["rent_docs","CNH","identity"]@1', '["rent_docs","CPF","identity"]@1'], ['["rent_docs","CPF","identity"]:modified'], RuleDriftKind::Modified, ['COMPLIANCE_ONLY'], 3], [$r2, $r3, $r4 ?? null, $r5 ?? null, $r6], 'exemplo 25.5');
        $this->assertEquals(['3:activate', '2:deactivate', '1:baseline'], self::versions($editor->history('rent_docs')), 'exemplo 25.5: a recusa não gravou');
        $this->assertCount(3, $catalog->findDocumentRules('contract'), 'exemplo 25.5: religado, o catálogo lê as exigências');
    }

    // =====================================================================
    // Support
    // =====================================================================

    private function assertNoSecretInMessages(): void
    {
        $this->assertTrue(count($this->messages) > 60, 'mensagens coletadas');
        foreach ($this->messages as $message) {
            $this->assertFalse(str_contains($message, self::SECRET) || str_contains($message, self::REASON), 'a mensagem não repete valor nem motivo: ' . $message);
        }
    }

    /**
     * The matrix of the contract: rent_docs (contract) with RG, CPF and CNH (CPF and CNH in the set identity), and
     * other_docs (claim, scenario pf) with PROOF.
     *
     * @param array<string, mixed> $env
     */
    private function seedMatrix(array $env): void
    {
        ($env['seedGroup'])(['code' => 'rent_docs', 'scope' => 'contract', 'sort_order' => 0, 'active' => 'Y']);
        ($env['seedGroup'])(['code' => 'other_docs', 'scope' => 'claim', 'scenario' => 'pf', 'sort_order' => 1, 'active' => 'Y']);
        ($env['seedRequirement'])(['group_code' => 'rent_docs', 'document_type_code' => 'RG', 'requirement_mode' => 'all', 'sort_order' => 0, 'active' => 'Y']);
        ($env['seedRequirement'])(['group_code' => 'rent_docs', 'document_type_code' => 'CPF', 'alternative_set_code' => 'identity', 'requirement_mode' => 'any', 'sort_order' => 1, 'active' => 'Y']);
        ($env['seedRequirement'])(['group_code' => 'rent_docs', 'document_type_code' => 'CNH', 'alternative_set_code' => 'identity', 'requirement_mode' => 'any', 'sort_order' => 2, 'active' => 'Y']);
        ($env['seedRequirement'])(['group_code' => 'other_docs', 'document_type_code' => 'PROOF', 'requirement_mode' => 'all', 'sort_order' => 0, 'active' => 'Y']);
    }

    /** The rows and the size of the history of a store: equal before and after an operation that wrote nothing. */
    private function fingerprint(IDocumentRequirementStore $store): string
    {
        return json_encode([
            array_map(static fn(array $r): string => DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Group, $r), $store->findGroups()),
            array_map(static fn(array $r): string => DocumentRequirementSnapshot::encode(DocumentRequirementEntity::Requirement, $r), $store->findRequirements()),
            count($store->history(null, null, 100000)),
        ], JSON_THROW_ON_ERROR);
    }

    /** The canonical key text, computed without the library. */
    private static function oracleKey(string $group, string $type, ?string $set): string
    {
        return json_encode([$group, $type, $set], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> The canonical group row of the oracle */
    private static function oracleGroup(string $code, string $scope, ?string $scenario, int $sort): array
    {
        return ['active' => true, 'code' => $code, 'description' => null, 'scenario' => $scenario, 'scope' => $scope, 'sort_order' => $sort, 'version' => 1];
    }

    /** @return array<string, mixed> The requirement columns of the oracle (without those of its group) */
    private static function oracleOwn(string $group, string $type, ?string $set, string $mode, ?string $condition, int $sort): array
    {
        return ['active' => true, 'alternative_set_code' => $set, 'condition_expression' => $condition, 'document_type_code' => $type, 'group_code' => $group, 'requirement_mode' => $mode, 'sort_order' => $sort, 'version' => 1];
    }

    /**
     * The visible requirement row of the model (its own columns and the scope and scenario of its group), or null.
     *
     * @param array<string, array<string, mixed>> $requirements
     * @param array<string, array<string, mixed>> $groups
     * @return array<string, mixed>|null
     */
    private static function visible(array $requirements, array $groups, string $key): ?array
    {
        $own = $requirements[$key] ?? null;
        $group = $own === null ? null : ($groups[$own['group_code']] ?? null);
        if ($group === null) {
            return null;
        }
        $row = $own + ['scope' => $group['scope'], 'scenario' => $group['scenario']];
        ksort($row, SORT_STRING);

        return $row;
    }

    /**
     * @param array<string, array<string, mixed>> $requirements
     * @param array<string, array<string, mixed>> $groups
     * @return array<string, array<string, mixed>>
     */
    private static function visibleAll(array $requirements, array $groups): array
    {
        $rows = [];
        foreach (array_keys($requirements) as $key) {
            $row = self::visible($requirements, $groups, (string) $key);
            if ($row !== null) {
                $rows[(string) $key] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $rows
     * @return array<string, mixed>
     */
    private static function sorted(array $rows): array
    {
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /** The photo of the oracle: the keys in order, the flags of the contract. */
    private static function oracleSnapshot(array $row): string
    {
        ksort($row, SORT_STRING);

        return json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * The drift of the oracle: [kind, row version, history version], or null.
     *
     * @param array{group: array<string, array<int, string>>, requirement: array<string, array<int, string>>} $photos
     * @param array<string, mixed>|null $row
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function drift(array $photos, string $entity, string $key, ?array $row): ?array
    {
        $versions = isset($photos[$entity][$key]) ? array_keys($photos[$entity][$key]) : [];
        if ($row === null) {
            return $versions === [] ? null : ['deleted', '-', (string) max($versions)];
        }
        if ($versions === []) {
            return ['no_history', (string) $row['version'], '-'];
        }
        $last = max($versions);
        if ($row['version'] > $last) {
            return ['version_ahead', (string) $row['version'], (string) $last];
        }
        if ($row['version'] === $last && self::oracleSnapshot($row) === $photos[$entity][$key][$last]) {
            return null;
        }

        return ['modified', (string) $row['version'], (string) $last];
    }

    /**
     * The input of the oracle: whether the editor refuses it before the transaction, and its canonical values.
     *
     * @param array<string, mixed> $changes
     * @param list<string> $editable
     * @param bool $described Whether the store keeps the description of a group
     * @return array{0: bool, 1: array<string, mixed>}
     */
    private static function oracleInput(array $changes, array $editable, bool $described): array
    {
        $canonical = [];
        foreach ($changes as $column => $value) {
            if (!in_array($column, $editable, true) || ($column === 'description' && !$described)) {
                return [true, []];
            }
            if ($column === 'sort_order') {
                if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/D', $value) === 1)) {
                    return [true, []];
                }
                $canonical[$column] = (int) $value;
            } elseif ($column === 'requirement_mode') {
                $mode = $value instanceof DocumentRequirementMode ? $value->value : strtolower(trim((string) $value));
                if (!in_array($mode, ['all', 'any', 'one_of_set'], true)) {
                    return [true, []];
                }
                $canonical[$column] = $mode;
            } else {
                $text = $value === null ? '' : trim($value);
                if (mb_strlen($text) > 255) {
                    return [true, []];
                }
                $canonical[$column] = $text === '' ? null : $text;
            }
        }

        return [false, $canonical];
    }

    /** A description of the sequences: 'LONG' stands for 256 characters. */
    private static function description(?string $value): ?string
    {
        return $value === 'LONG' ? str_repeat('d', 256) : $value;
    }

    /** A group of the oracle in the values a database holds. */
    private static function storedGroup(array $row): array
    {
        $row['active'] = $row['active'] ? 'Y' : 'N';

        return $row;
    }

    /** A requirement of the oracle in the values a database holds. */
    private static function storedRequirement(array $row): array
    {
        $row['active'] = $row['active'] ? 'Y' : 'N';

        return $row;
    }

    private static function revisionText(?DocumentRequirementRevision $revision): string
    {
        return $revision === null ? 'null' : implode('|', [$revision->entity->value, $revision->entityKey, $revision->version, $revision->kind->value, $revision->snapshot, $revision->snapshotHash, implode(',', $revision->changedFields), $revision->reason, $revision->origin, $revision->changedAt->format('Y-m-d H:i:s.u e'), (string) $revision->changedBy, (string) $revision->changeId]);
    }

    /**
     * @param list<DocumentRequirementRevision|null> $revisions
     * @return list<string>
     */
    private static function revisionKeys(array $revisions): array
    {
        return array_map(static fn(?DocumentRequirementRevision $r): string => $r === null ? 'none' : sprintf('%s:%s@%d:%s', $r->entity->value, $r->entityKey, $r->version, $r->kind->value), $revisions);
    }

    /**
     * @param list<DocumentRequirementRevision> $revisions
     * @return list<string>
     */
    private static function versions(array $revisions): array
    {
        return array_map(static fn(DocumentRequirementRevision $r): string => $r->version . ':' . $r->kind->value, $revisions);
    }

    /**
     * @param list<DocumentRequirementDrift> $drifts
     * @return list<string>
     */
    private static function driftKeys(array $drifts): array
    {
        return array_map(static fn(DocumentRequirementDrift $d): string => sprintf('%s:%s:%s:%s:%s', $d->entity->value, $d->entityKey, $d->kind->value, $d->rowVersion ?? '-', $d->historyVersion ?? '-'), $drifts);
    }

    /**
     * @template T
     * @param list<T> $values
     * @return T
     */
    private static function pick(Randomizer $random, array $values): mixed
    {
        return $values[$random->getInt(0, count($values) - 1)];
    }

    /** A clock that moves one second and one microsecond per change, from 2026-12-01 09:00 in São Paulo. */
    private function clock(): Closure
    {
        return function (): DateTimeImmutable {
            $this->tick++;

            return (new DateTimeImmutable('2026-12-01 09:00:00.000000', new DateTimeZone('America/Sao_Paulo')))
                ->modify(sprintf('+%d seconds +%d microseconds', $this->tick, $this->tick));
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function memoryEnvironment(): array
    {
        $store = new InMemoryDocumentRequirementStore();
        $group = static fn(array $row): array => array_intersect_key($row, array_flip(InMemoryDocumentRequirementStore::GROUP_INPUT_COLUMNS));
        $own = static fn(array $row): array => array_intersect_key($row, array_flip(InMemoryDocumentRequirementStore::REQUIREMENT_INPUT_COLUMNS));

        return [
            'store' => $store,
            'seedGroup' => static fn(array $row) => $store->putGroup($row),
            'seedRequirement' => static fn(array $row) => $store->putRequirement($row),
            'tamperGroup' => static function (string $code, string $column, mixed $value) use ($store, $group): void {
                $store->putGroup([$column => $value] + $group($store->findGroup($code)));
            },
            'bumpGroup' => static function (string $code) use ($store, $group): void {
                $row = $store->findGroup($code);
                $store->putGroup(['version' => $row['version'] + 1] + $group($row));
            },
            'tamperRequirement' => static function (DocumentRequirementKey $key, string $column, mixed $value) use ($store, $own): void {
                $store->putRequirement([$column => $value] + $own($store->findRequirement($key)));
            },
            'bumpRequirement' => static function (DocumentRequirementKey $key) use ($store, $own): void {
                $row = $store->findRequirement($key);
                $store->putRequirement(['version' => $row['version'] + 1] + $own($row));
            },
            'deleteGroup' => static fn(string $code) => $store->removeGroup($code),
            'deleteRequirement' => static fn(DocumentRequirementKey $key) => $store->removeRequirement($key),
            'pdo' => null,
            'description' => true,
        ];
    }

    /**
     * The environment over a migrated database: the store of the catalog (with the description of the group mapped,
     * COLUMNS_SINCE_2_17, or not), and the changes a script would make.
     *
     * @return array<string, mixed>
     */
    private static function pdoEnvironment(PDO $pdo, bool $description = false): array
    {
        $groupId = static function (string $code) use ($pdo): mixed {
            $statement = $pdo->prepare('SELECT id FROM document_requirement_group WHERE code = ?');
            $statement->execute([$code]);

            return $statement->fetchColumn();
        };
        $requirementId = static function (DocumentRequirementKey $key) use ($pdo): mixed {
            $statement = $pdo->prepare('SELECT t.id FROM document_requirement_group g INNER JOIN document_requirement t ON t.group_id = g.id WHERE g.code = ? AND t.document_type_code = ? AND ' . ($key->alternativeSetCode === null ? 't.alternative_set_code IS NULL' : 't.alternative_set_code = ?'));
            $statement->execute(array_values(array_filter([$key->groupCode, $key->documentTypeCode, $key->alternativeSetCode], static fn($v): bool => $v !== null)));

            return $statement->fetchColumn();
        };
        $insert = static function (string $table, array $row) use ($pdo): void {
            $row = array_filter($row, static fn($v): bool => $v !== null);
            $row['id'] = 1 + (int) $pdo->query("SELECT COALESCE(MAX(id), 0) FROM {$table}")->fetchColumn();
            $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?'))))->execute(array_values($row));
        };

        return [
            'store' => PdoDocumentRequirementStore::forCatalog($pdo, new PdoRuleCatalog($pdo, columns: $description ? PdoRuleCatalog::COLUMNS_SINCE_2_17 : [])),
            'seedGroup' => static fn(array $row) => $insert('document_requirement_group', $row),
            'seedRequirement' => static function (array $row) use ($insert, $groupId): void {
                $row['group_id'] = $groupId($row['group_code']);
                unset($row['group_code']);
                $insert('document_requirement', $row);
            },
            'tamperGroup' => static fn(string $code, string $column, mixed $value) => $pdo->prepare("UPDATE document_requirement_group SET {$column} = ? WHERE code = ?")->execute([$value, $code]),
            'bumpGroup' => static fn(string $code) => $pdo->prepare('UPDATE document_requirement_group SET version = version + 1 WHERE code = ?')->execute([$code]),
            'tamperRequirement' => static fn(DocumentRequirementKey $key, string $column, mixed $value) => $pdo->prepare("UPDATE document_requirement SET {$column} = ? WHERE id = ?")->execute([$value, $requirementId($key)]),
            'bumpRequirement' => static fn(DocumentRequirementKey $key) => $pdo->prepare('UPDATE document_requirement SET version = version + 1 WHERE id = ?')->execute([$requirementId($key)]),
            'deleteGroup' => static function (string $code) use ($pdo, $groupId): void {
                $id = $groupId($code);
                $pdo->prepare('DELETE FROM document_requirement WHERE group_id = ?')->execute([$id]);
                $pdo->prepare('DELETE FROM document_requirement_group WHERE id = ?')->execute([$id]);
            },
            'deleteRequirement' => static fn(DocumentRequirementKey $key) => $pdo->prepare('DELETE FROM document_requirement WHERE id = ?')->execute([$requirementId($key)]),
            'pdo' => $pdo,
            'description' => $description,
        ];
    }

    /**
     * A connection whose schema was reset (the reference DDL with the migrations 2.13.0 and 2.17.0 of forward 067, and
     * the description of the group of forward 066 when $description).
     */
    private function fresh(Closure $connect, bool $description = true): PDO
    {
        $pdo = $connect();
        self::resetSchema($pdo, $description);

        return $pdo;
    }

    /**
     * The three statements of the migration 2.17.0 of the header of the reference DDL.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function migration(): array
    {
        $ddl = (string) file_get_contents(self::DDL);
        preg_match('/^--   (ALTER TABLE document_requirement_group ADD COLUMN version [^;]+);/m', $ddl, $group);
        preg_match('/^--   (ALTER TABLE document_requirement ADD COLUMN version [^;]+);/m', $ddl, $requirement);
        preg_match('/^--   (CREATE TABLE IF NOT EXISTS document_requirement_change \(.*?\n--   \));/ms', $ddl, $create);
        if (!isset($group[1], $requirement[1], $create[1])) {
            throw new RuntimeException('the migration 2.17.0 is not in the header of the DDL');
        }

        return [$group[1], $requirement[1], (string) preg_replace('/^--   /m', '', $create[1])];
    }

    private static function resetSchema(PDO $pdo, bool $description = true): void
    {
        self::dropSchema($pdo);
        self::loadDdl($pdo, (string) file_get_contents(self::DDL));
        foreach (self::migration() as $statement) {
            $pdo->exec($statement);
        }
        if ($description) {
            $pdo->exec(self::descriptionMigration());
        }
    }

    /** The statement of the migration 2.17.0 of forward 066 in the header of the DDL: the description of a group. */
    private static function descriptionMigration(): string
    {
        if (preg_match('/^--   (ALTER TABLE document_requirement_group ADD COLUMN description [^;]+);/m', (string) file_get_contents(self::DDL), $match) !== 1) {
            throw new RuntimeException('the migration of the description of a group is not in the header of the DDL');
        }

        return $match[1];
    }

    private static function dropSchema(PDO $pdo): void
    {
        foreach (['document_requirement_change', 'business_rule_change', 'document_requirement', 'document_requirement_group', 'business_rule'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    /** Runs a DDL script: drops `--` comment lines and executes each `;`-terminated statement. */
    private static function loadDdl(PDO $pdo, string $ddl): void
    {
        $lines = array_filter(explode("\n", $ddl), static fn(string $line): bool => !str_starts_with(ltrim($line), '--'));
        foreach (explode(';', implode("\n", $lines)) as $statement) {
            if (trim($statement) !== '') {
                $pdo->exec($statement);
            }
        }
    }

    private static function sqliteEmpty(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private static function connectFromEnvironment(string $family): ?PDO
    {
        $prefix = 'ASPEC_PDO_' . strtoupper($family);
        $dsn = getenv($prefix . '_DSN');
        if ($dsn === false || $dsn === '') {
            return null;
        }
        $user = getenv($prefix . '_USER');
        $password = getenv($prefix . '_PASSWORD');

        return new PDO($dsn, $user === false ? null : $user, $password === false ? null : $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
