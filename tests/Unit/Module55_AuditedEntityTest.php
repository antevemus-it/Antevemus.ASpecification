<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Unit;

use Antevemus\ASpecification\Auditing\ChangeOperation;
use Antevemus\ASpecification\Auditing\ChangeRecord;
use Antevemus\ASpecification\Auditing\Exceptions\AuditTrailMissingException;
use Antevemus\ASpecification\Auditing\InMemoryAuditTrail;
use Antevemus\ASpecification\Auditing\ISensitiveDataPolicy;
use Antevemus\ASpecification\Auditing\RedactedValue;
use Antevemus\ASpecification\Auditing\SensitiveNamePolicy;
use Antevemus\ASpecification\Auditing\PdoAuditTrail;
use Antevemus\ASpecification\Auditing\StaticAuditActorProvider;
use Antevemus\ASpecification\Persistence\InMemoryQueryLogger;
use Antevemus\ASpecification\Repositories\Pdo\Exceptions\EntityMappingException;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\EntityMapping;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\IdStrategy;
use Antevemus\ASpecification\Repositories\Pdo\PdoRepository;
use Antevemus\ASpecification\Spec;
use Antevemus\ASpecification\Specifications\PredicateSpecification;
use Antevemus\ASpecification\Tests\Support\AuditedAccount;
use Antevemus\ASpecification\Tests\Support\AuditedInvoice;
use Antevemus\ASpecification\Tests\Support\AuditedInvoiceLine;
use Antevemus\ASpecification\Tests\Support\AuditedUser;
use Antevemus\ASpecification\Tests\Support\PlainAccount;
use Antevemus\ASpecification\Tests\Support\ReadmeAuditedCustomer;
use Antevemus\ASpecification\Tests\Support\ReadmeBlocks;
use Antevemus\ASpecification\Tests\Support\ReadmeProjectMember;
use Antevemus\ASpecification\Tests\TestCase;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Module 55 - Audited Entities in PdoRepository (2.20.0, forward 070)
 *
 * - D1: #[Audited(exclude:)] read from the class, the builder audited(), exclusions resolved by
 *   property or column, an unknown name or the identifier refused
 * - D2/D3: insert, update with the changed columns only, nothing for an update without change,
 *   soft and hard removal as delete, revival as update
 * - D4: no extra statement for an entity that is neither audited nor listened to
 * - D5: updateWhere(), removeAllEntitiesSpecifiedBy() (compiled and in memory), insertAll() and
 *   the cascade record one change per row
 * - D6: PdoAuditTrail rolled back with the write
 * - D7/D8/D9: actor and context from the provider; refused without a trail; onChange()
 * - D11: sensitive data recorded as changed without its values: by name (SensitiveNamePolicy, on by
 *   default), by #[Audited(sensitive:)], by value (a policy of the application or of a satellite)
 *
 * @version 2.20.0
 */
final class Module55_AuditedEntityTest extends TestCase
{
    private const AT = '2026-12-08 10:00:00.123456';

    /** Database of the portable run (null: a new SQLite in memory per bench). */
    private ?PDO $target = null;

    private string $family = 'sqlite';

    public function run(): void
    {
        $this->testMapping();
        $this->testChangeRecordValidation();
        if (!extension_loaded('pdo_sqlite')) {
            fwrite(STDOUT, "    [AVISO] pdo_sqlite ausente; o Módulo 55 roda só os testes de mapeamento.\n");
            return;
        }
        $this->testPdoAuditTrailConfiguration();
        $this->testPdoAuditTrailRows();
        $this->testInMemoryTrailReturnsLists();
        $this->testSameStoredValue();
        $this->testSensitiveNames();
        $this->testSensitiveData();
        $this->runPortableSuite();
        $this->testNoCostWithoutTracking();
        $this->testOnChangeOfAPlainEntity();
        $this->testExample174BlocksAreTheSameInBothLanguages();
        $this->testExample174RunsAsWritten();
        $this->testExample175RunsAsWritten();

        // The same writes on the databases of the suite, when their DSN is given (as in CI)
        foreach (['pgsql' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'] as $family => $label) {
            $pdo = $this->connectFromEnvironment($family);
            if ($pdo === null) {
                fwrite(STDOUT, '    [AVISO] ASPEC_PDO_' . strtoupper($family) . "_DSN não definido; Módulo 55 em {$label} pulado.\n");
                continue;
            }
            [$this->target, $this->family] = [$pdo, $family === 'mariadb' ? 'mysql' : $family];
            try {
                $this->runPortableSuite();
            } finally {
                $this->dropTables($pdo);
                [$this->target, $this->family] = [null, 'sqlite'];
            }
            fwrite(STDOUT, "    [070] {$label} " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ": suíte portável OK\n");
        }
    }

    private function runPortableSuite(): void
    {
        $this->testRefusedWithoutTrail();
        $this->testInsertUpdateDeleteOfOneEntity();
        $this->testSetOperations();
        $this->testInsertAllAndCascade();
        $this->testPdoTrailFollowsTheTransaction();
    }

    private function testMapping(): void
    {
        $mapping = EntityMapping::fromAttributes(AuditedAccount::class);
        $this->assertTrue($mapping->isAudited(), '#[Audited] lido da classe');
        $this->assertEquals(['secret_hash'], $mapping->getAuditExcludedColumns(), 'exclusão pelo nome da propriedade vira a coluna');
        $this->assertEquals(['secret'], $mapping->describe()['audited'], 'describe() leva o #[Audited]');
        $this->assertFalse(EntityMapping::fromAttributes(PlainAccount::class)->isAudited(), 'sem o atributo');
        $this->assertFalse(array_key_exists('audited', EntityMapping::fromAttributes(PlainAccount::class)->describe()), 'describe() sem a chave quando não auditada');

        $base = EntityMapping::for(PlainAccount::class)->table('aspec_plain_account')->id('id', IdStrategy::Assigned)->column('name')->column('balance');
        $this->assertEquals(['balance'], $base->audited(['balance', 'balance'])->getAuditExcludedColumns(), 'pela coluna, sem repetir');
        $this->assertEquals([], $base->audited()->getAuditExcludedColumns(), 'sem exclusões');
        $this->assertTrue($base->audited()->isAudited() && !$base->isAudited(), 'audited() devolve cópia');
        $this->assertFalse($base->equals($base->audited()), 'equals() distingue');
        $this->assertThrows(EntityMappingException::class, fn() => $base->audited(['nope'])->assertComplete(), 'nome desconhecido');
        $this->assertThrows(EntityMappingException::class, fn() => $base->audited(['id'])->assertComplete(), 'o identificador não sai da trilha');
        $this->assertThrows(EntityMappingException::class, fn() => $base->audited([''])->assertComplete(), 'nome vazio');
        $this->assertThrows(EntityMappingException::class, fn() => $base->audited([3]), 'nome que não é texto');
        $this->assertThrows(EntityMappingException::class, fn() => new PdoRepository(new PDO('sqlite::memory:'), $base->audited(['nope'])), 'o repositório recusa o mapeamento');

        $soft = EntityMapping::for(PlainAccount::class)->table('t')->id('id', IdStrategy::Assigned)->column('name')->softDelete('deleted_at');
        $this->assertEquals(['deleted_at'], $soft->audited(['deleted_at'])->getAuditExcludedColumns(), 'a marca não mapeada também se exclui');
    }

    private function testRefusedWithoutTrail(): void
    {
        [$pdo, $accounts] = $this->bench();
        $accounts->withAuditTrail(new InMemoryAuditTrail());
        $bare = PdoRepository::forEntity($pdo, AuditedAccount::class);
        $this->assertTrue($bare->getAuditTrail() === null, 'sem trilha');
        $e = $this->assertThrows(AuditTrailMissingException::class, fn() => $bare->put(new AuditedAccount(1, 'Ana')), 'put() recusado');
        $this->assertEquals(AuditedAccount::class, $e->entityClass);
        $this->assertTrue(str_contains($e->getMessage(), 'withAuditTrail()'), 'a mensagem diz o que fazer');
        $this->assertThrows(AuditTrailMissingException::class, fn() => $bare->insertAll([new AuditedAccount(1, 'Ana')]), 'insertAll() recusado');
        $this->assertThrows(AuditTrailMissingException::class, fn() => $bare->updateWhere(Spec::alwaysTrue(), ['balance' => 1]), 'updateWhere() recusado');
        $this->assertThrows(AuditTrailMissingException::class, fn() => $bare->removeAllEntitiesSpecifiedBy(Spec::alwaysTrue()), 'removeAll recusado');
        $this->assertThrows(AuditTrailMissingException::class, fn() => $bare->remove(new AuditedAccount(1, 'Ana')), 'remove() recusado');
        $this->assertEquals(0, $this->count($pdo, 'aspec_audited_account'), 'nada gravado');
    }

    private function testInsertUpdateDeleteOfOneEntity(): void
    {
        [$pdo, $accounts, $trail] = $this->bench();
        $accounts->withAuditTrail($trail, new StaticAuditActorProvider('ana.lima', ['tenant' => 'acme']));

        $ana = new AuditedAccount(1, 'Ana', 100, 'h1');
        $accounts->put($ana);
        [$insert] = $trail->records();
        $this->assertEquals(ChangeOperation::Insert, $insert->operation);
        $this->assertEquals(AuditedAccount::class, $insert->entityClass);
        $this->assertEquals('aspec_audited_account', $insert->table);
        $this->assertEquals('1', $insert->entityId);
        $this->assertEquals(['id' => ['new' => 1], 'name' => ['new' => 'Ana'], 'balance' => ['new' => 100], 'deleted_at' => ['new' => null]], $insert->changes, 'INSERT: os novos, sem o segredo');
        $this->assertEquals('ana.lima', $insert->actor);
        $this->assertEquals(['tenant' => 'acme'], $insert->context);
        $this->assertEquals(self::AT, $insert->occurredAt->format('Y-m-d H:i:s.u'), 'instante do relógio, sem truncar');

        $ana->balance = 150;
        $accounts->put($ana);
        $update = $trail->records()[1];
        $this->assertEquals(ChangeOperation::Update, $update->operation);
        $this->assertEquals(['balance' => ['old' => 100, 'new' => 150]], $update->changes, 'UPDATE: só a coluna que mudou');
        $this->assertEquals(100, $update->oldValue('balance'));
        $this->assertEquals(150, $update->newValue('balance'));
        $this->assertEquals(['balance'], $update->columns());

        $accounts->put($ana);
        $this->assertCount(2, $trail->records(), 'UPDATE sem mudança: nenhum registro');
        $ana->secret = 'h2';
        $accounts->put($ana);
        $this->assertCount(2, $trail->records(), 'mudança só na coluna excluída: nenhum registro');
        $this->assertEquals('h2', $this->scalar($pdo, 'SELECT secret_hash FROM aspec_audited_account WHERE id = 1'), 'mas gravou');

        $this->assertTrue($accounts->remove($ana), 'exclusão lógica');
        $delete = $trail->records()[2];
        $this->assertEquals(ChangeOperation::Delete, $delete->operation);
        $this->assertEquals(['id' => ['old' => 1], 'name' => ['old' => 'Ana'], 'balance' => ['old' => 150], 'deleted_at' => ['old' => null]], $delete->changes, 'DELETE lógico: os anteriores');
        $this->assertFalse($accounts->remove($ana), 'remover de novo não remove');
        $this->assertCount(3, $trail->records(), 'e não registra');

        $accounts->put($ana);
        $revive = $trail->records()[3];
        $this->assertEquals(ChangeOperation::Update, $revive->operation, 'reviver é UPDATE');
        $this->assertEquals(['deleted_at'], $revive->columns());
        $this->assertEquals(null, $revive->newValue('deleted_at'));
        $this->assertTrue($revive->oldValue('deleted_at') !== null, 'a marca anterior');

        $accounts->remove($ana);
        $this->assertTrue($accounts->forceRemove($ana), 'exclusão física de linha marcada');
        $hard = $trail->records()[5];
        $this->assertEquals(ChangeOperation::Delete, $hard->operation, 'DELETE físico de linha marcada');
        $this->assertTrue($hard->oldValue('deleted_at') !== null);
        $this->assertCount(6, $trail->recordsOf(AuditedAccount::class, '1'), 'recordsOf() filtra pela linha');
        $this->assertCount(0, $trail->recordsOf(AuditedAccount::class, '2'));
        $this->assertCount(0, $trail->recordsOf(PlainAccount::class, '1'));

        // putAll() with a repeated identifier: one record per row, the net change
        $trail->clear();
        $b = new AuditedAccount(2, 'Bia', 10);
        $c = new AuditedAccount(3, 'Caio', 20);
        $accounts->putAll([$b, $c]);
        $this->assertEquals(['2', '3'], array_map(static fn(ChangeRecord $r): string => $r->entityId, $trail->records()), 'putAll(): um por linha');
        $b->balance = 11;
        $c->name = 'Caio Silva';
        $accounts->putAll([$b, $c, $b]);
        $this->assertEquals([['2', ['balance']], ['3', ['name']]], array_map(static fn(ChangeRecord $r): array => [$r->entityId, $r->columns()], array_slice($trail->records(), 2)), 'putAll() com repetição: a mudança líquida');
    }

    private function testSetOperations(): void
    {
        [$pdo, $accounts, $trail] = $this->bench();
        $accounts->withAuditTrail($trail);
        $accounts->putAll([new AuditedAccount(1, 'Ana', 1), new AuditedAccount(2, 'Bia', 2), new AuditedAccount(3, 'Caio', 3), new AuditedAccount(4, 'Davi', 4)]);
        $trail->clear();

        // MySQL counts the rows whose values changed (see updateWhere()); the records do not depend on it
        $this->assertEquals($this->family === 'mysql' ? 2 : 3, $accounts->updateWhere(Spec::property('id', Spec::in(1, 2, 3)), ['name' => 'Bia']), 'updateWhere() compilado');
        $this->assertEquals([['1', ['name' => ['old' => 'Ana', 'new' => 'Bia']]], ['3', ['name' => ['old' => 'Caio', 'new' => 'Bia']]]], array_map(static fn(ChangeRecord $r): array => [$r->entityId, $r->changes], $trail->records()), 'um por linha; a que não mudou, nenhum');
        $this->assertTrue($trail->records()[0]->actor === null && $trail->records()[0]->context === [], 'sem provedor: sem autor nem contexto');

        $trail->clear();
        $this->assertEquals(0, $accounts->updateWhere(Spec::property('id', Spec::equals(99)), ['name' => 'X']), 'nada casa');
        $this->assertCount(0, $trail->records(), 'nada casa: nenhum registro');

        $closure = new PredicateSpecification(static fn(AuditedAccount $a): bool => $a->balance === 4);
        $this->assertEquals(1, $accounts->withInMemoryFallback()->updateWhere($closure, ['balance' => 40]), 'updateWhere() avaliado em PHP');
        $this->assertEquals([['4', ['balance' => ['old' => 4, 'new' => 40]]]], array_map(static fn(ChangeRecord $r): array => [$r->entityId, $r->changes], $trail->records()));

        $trail->clear();
        $this->assertEquals(2, $accounts->removeAllEntitiesSpecifiedBy(Spec::property('id', Spec::in(1, 2))), 'remoção compilada (lógica)');
        $this->assertEquals([['1', ChangeOperation::Delete], ['2', ChangeOperation::Delete]], array_map(static fn(ChangeRecord $r): array => [$r->entityId, $r->operation], $trail->records()));
        $this->assertEquals(0, $accounts->removeAllEntitiesSpecifiedBy(Spec::property('id', Spec::in(1, 2))), 'já marcadas');
        $this->assertCount(2, $trail->records(), 'já marcadas: nenhum registro');

        $trail->clear();
        $closure = new PredicateSpecification(static fn(AuditedAccount $a): bool => $a->id === 3);
        $this->assertEquals(1, $accounts->removeAllEntitiesSpecifiedBy($closure), 'remoção avaliada em PHP');
        $this->assertEquals([['3', ChangeOperation::Delete]], array_map(static fn(ChangeRecord $r): array => [$r->entityId, $r->operation], $trail->records()));
        $accounts->withInMemoryFallback(false);

        // Hard removal through a mapping without soft delete
        $lines = $this->lines($pdo)->withAuditTrail($lineTrail = new InMemoryAuditTrail());
        $lines->putAll([new AuditedInvoiceLine('a'), new AuditedInvoiceLine('b')]);
        $lineTrail->clear();
        $this->assertEquals(2, $lines->removeAllEntitiesSpecifiedBy(Spec::alwaysTrue()), 'DELETE compilado');
        $this->assertEquals([ChangeOperation::Delete, ChangeOperation::Delete], array_map(static fn(ChangeRecord $r): ChangeOperation => $r->operation, $lineTrail->records()));
        $this->assertEquals('a', $lineTrail->records()[0]->oldValue('sku'));
        $this->assertEquals(0, $this->count($pdo, 'aspec_audited_invoice_line'));

        $one = new AuditedInvoiceLine('c');
        $lines->put($one);
        $lineTrail->clear();
        $this->assertTrue($lines->remove($one), 'remove() físico');
        $this->assertEquals([ChangeOperation::Delete], array_map(static fn(ChangeRecord $r): ChangeOperation => $r->operation, $lineTrail->records()));
        $this->assertFalse($lines->remove($one), 'já removida');
        $this->assertCount(1, $lineTrail->records(), 'já removida: nenhum registro');
    }

    private function testInsertAllAndCascade(): void
    {
        [$pdo, $accounts, $trail] = $this->bench();
        $accounts->withAuditTrail($trail);
        $this->assertEquals(2, $accounts->insertAll([new AuditedAccount(7, 'Gil', 7), new AuditedAccount(8, 'Hel', 8)]));
        $this->assertEquals([['7', ChangeOperation::Insert], ['8', ChangeOperation::Insert]], array_map(static fn(ChangeRecord $r): array => [$r->entityId, $r->operation], $trail->records()), 'insertAll(): um por linha');

        $invoiceTrail = new InMemoryAuditTrail();
        $lineTrail = new InMemoryAuditTrail();
        $lines = $this->lines($pdo)->withAuditTrail($lineTrail);
        $invoices = PdoRepository::forEntity($pdo, AuditedInvoice::class)->withAuditTrail($invoiceTrail)->withRelated($lines);
        $invoice = new AuditedInvoice('NF-1');
        $invoice->lines = [new AuditedInvoiceLine('x'), new AuditedInvoiceLine('y')];
        $invoices->put($invoice);
        $this->assertEquals([ChangeOperation::Insert], array_map(static fn(ChangeRecord $r): ChangeOperation => $r->operation, $invoiceTrail->records()), 'a nota');
        $this->assertEquals('NF-1', $invoiceTrail->records()[0]->newValue('number'));
        $this->assertEquals(['x', 'y'], array_map(static fn(ChangeRecord $r): mixed => $r->newValue('sku'), $lineTrail->records()), 'as linhas, pela trilha delas');
        $this->assertEquals((string) $invoice->getEntityId(), (string) $lineTrail->records()[0]->newValue('invoice_id'), 'a chave do pai gravada');

        array_pop($invoice->lines);
        $invoices->put($invoice);
        $this->assertEquals(ChangeOperation::Delete, $lineTrail->records()[2]->operation, 'órfã removida pela cascata');
        $this->assertCount(1, $invoiceTrail->records(), 'a nota não mudou');

        $invoices->remove($invoice);
        $this->assertEquals(ChangeOperation::Delete, $invoiceTrail->records()[1]->operation, 'a nota removida');
        $this->assertEquals(ChangeOperation::Delete, $lineTrail->records()[3]->operation, 'a linha restante, pela cascata');

        // Batch inserted by the cascade (insertAll() of the child repository)
        $fresh = new AuditedInvoice('NF-2');
        $fresh->lines = [new AuditedInvoiceLine('z')];
        $invoices->insertAll([$fresh]);
        $this->assertEquals('z', $lineTrail->records()[4]->newValue('sku'), 'cascata do insertAll()');
    }

    private function testPdoTrailFollowsTheTransaction(): void
    {
        [$pdo, $accounts] = $this->bench();
        $trail = new PdoAuditTrail($pdo);
        $accounts->withAuditTrail($trail, new StaticAuditActorProvider('job', ['run' => '7']));
        $accounts->put(new AuditedAccount(1, 'Ana', 1, 'h0'));
        $this->assertEquals(1, $this->count($pdo, 'audit_trail'), 'gravado na tabela');

        $accounts->afterPut(static function (): void {
            throw new RuntimeException('falha depois da escrita');
        });
        $this->assertThrows(RuntimeException::class, fn() => $accounts->put(new AuditedAccount(2, 'Bia', 2)));
        $this->assertEquals(1, $this->count($pdo, 'audit_trail'), 'rollback da escrita desfaz a trilha');
        $this->assertEquals(1, $this->count($pdo, 'aspec_audited_account'), 'e a escrita');

        [$record] = $trail->recordsOf(AuditedAccount::class, '1');
        $this->assertEquals(ChangeOperation::Insert, $record->operation);
        $this->assertEquals('job', $record->actor);
        $this->assertEquals(['run' => '7'], $record->context);
        $this->assertEquals(self::AT, $record->occurredAt->format('Y-m-d H:i:s.u'));
    }

    private function testNoCostWithoutTracking(): void
    {
        [$pdo] = $this->bench();
        $count = static function (PdoRepository $repository, callable $write): int {
            $logger = new InMemoryQueryLogger();
            $repository->withQueryLogger($logger);
            $write($repository);
            $repository->withQueryLogger(null);

            return count($logger->statements());
        };
        $plain = PdoRepository::forEntity($pdo, PlainAccount::class);
        $p = new PlainAccount(1, 'Ana');
        $this->assertEquals(2, $count($plain, fn(PdoRepository $r) => $r->put($p)), 'put() novo: existência + INSERT, como na 2.19.0');
        $p->balance = 5;
        $this->assertEquals(2, $count($plain, fn(PdoRepository $r) => $r->put($p)), 'put() existente: existência + UPDATE');
        $this->assertEquals(1, $count($plain, fn(PdoRepository $r) => $r->updateWhere(Spec::alwaysTrue(), ['balance' => 6])), 'updateWhere(): um comando');
        $this->assertEquals(1, $count($plain, fn(PdoRepository $r) => $r->removeAllEntitiesSpecifiedBy(Spec::alwaysTrue())), 'removeAll: um comando');

        $audited = PdoRepository::forEntity($pdo, AuditedAccount::class)->withAuditTrail(new InMemoryAuditTrail());
        $a = new AuditedAccount(1, 'Ana');
        $this->assertEquals(3, $count($audited, fn(PdoRepository $r) => $r->put($a)), 'auditada: a leitura de antes substitui a existência; só a de depois a mais');
    }

    private function testOnChangeOfAPlainEntity(): void
    {
        [$pdo] = $this->bench();
        $seen = [];
        $plain = PdoRepository::forEntity($pdo, PlainAccount::class);
        $same = $plain->onChange(static function (ChangeRecord $change, PdoRepository $repository) use (&$seen): void {
            $seen[] = [$change->operation, $change->changes, $repository->getMapping()->getEntityClass()];
        });
        $this->assertTrue($same === $plain, 'onChange() devolve o próprio repositório');
        $plain->put(new PlainAccount(1, 'Ana', 3));
        $this->assertEquals([[ChangeOperation::Insert, ['id' => ['new' => 1], 'name' => ['new' => 'Ana'], 'balance' => ['new' => 3]], PlainAccount::class]], $seen, 'sem #[Audited]: todas as colunas, sem exigir trilha');

        $trail = new InMemoryAuditTrail();
        $calls = 0;
        $accounts = PdoRepository::forEntity($pdo, AuditedAccount::class)->withAuditTrail($trail)->onChange(static function () use (&$calls): void {
            $calls++;
        });
        $accounts->put(new AuditedAccount(1, 'Ana'));
        $this->assertTrue($calls === 1 && count($trail->records()) === 1, 'auditada com ouvinte: trilha e ouvinte');

        $plain->onChange(static function (): void {
            throw new RuntimeException('ouvinte recusa');
        });
        $this->assertThrows(RuntimeException::class, fn() => $plain->put(new PlainAccount(2, 'Bia')));
        $this->assertEquals(1, $this->count($pdo, 'aspec_plain_account'), 'exceção do ouvinte desfaz a escrita');
    }

    private function testChangeRecordValidation(): void
    {
        $at = new DateTimeImmutable(self::AT);
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '', ChangeOperation::Insert, ['a' => ['new' => 1]], $at), 'identificador vazio');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Insert, [], $at), 'sem mudança');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Insert, ['a' => ['old' => 1]], $at), 'INSERT com old');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Delete, ['a' => ['new' => 1]], $at), 'DELETE com new');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Update, ['a' => ['new' => 1]], $at), 'UPDATE sem old');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Update, [0 => ['old' => 1, 'new' => 2]], $at), 'coluna sem nome');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Update, ['a' => 1], $at), 'mudança que não é par');
        $this->assertThrows(InvalidArgumentException::class, fn() => new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Insert, ['a' => ['new' => 1]], $at, null, ['k' => 1]), 'contexto não textual');
        $ok = new ChangeRecord(PlainAccount::class, 't', '1', ChangeOperation::Update, ['a' => ['old' => null, 'new' => 2]], $at);
        $this->assertTrue($ok->oldValue('a') === null && $ok->newValue('a') === 2 && $ok->oldValue('zz') === null && $ok->newValue('zz') === null, 'leitura dos valores');
    }

    private function testPdoAuditTrailConfiguration(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $refused = function (array $arguments, string $fragment, string $label) use ($pdo): void {
            $e = $this->assertThrows(InvalidArgumentException::class, fn() => new PdoAuditTrail($pdo, ...$arguments), $label);
            $this->assertTrue(str_contains($e->getMessage(), $fragment), "{$label}: «{$e->getMessage()}»");
        };
        $refused(['audit trail'], 'Audit trail table "audit trail" is not a plain SQL identifier.', 'tabela inválida');
        $refused([''], 'Audit trail table "" is not', 'tabela vazia');
        $refused(['audit_trail', 'x;y'], 'Audit trail schema "x;y" is not a plain SQL identifier.', 'esquema inválido');
        $refused(['audit_trail', '', ['nope' => 'x']], 'Unknown audit trail column "nope". Expected one of: audit_id, entity_class, table_name, entity_id, operation, changes, actor, context, occurred_at.', 'coluna desconhecida');
        $refused(['audit_trail', '', [0 => 'x']], 'Unknown audit trail column "0"', 'coluna sem nome');
        $refused(['audit_trail', '', ['actor' => 'who am i']], 'Audit trail column "who am i" (canonical actor) is not a plain SQL identifier.', 'coluna real inválida');
        $refused(['audit_trail', '', ['actor' => 5]], 'Audit trail column "int" (canonical actor)', 'coluna real que não é texto');

        // Schema and column map: the rows go to aud.trail, with the real names
        $pdo->exec("ATTACH DATABASE ':memory:' AS aud");
        $ddl = (string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql');
        $ddl = str_replace(['audit_trail (', ' changes ', ' actor '], ['aud.trail (', ' diff ', ' who '], $ddl);
        $pdo->exec($ddl);
        $trail = new PdoAuditTrail($pdo, 'trail', 'aud', ['changes' => 'diff', 'actor' => 'who']);
        $trail->record(new ChangeRecord(AuditedAccount::class, 't', '7', ChangeOperation::Insert, ['name' => ['new' => 'Ana']], new DateTimeImmutable(self::AT), 'ana', []));
        $this->assertEquals(['ana', '{"name":{"new":"Ana"}}'], $pdo->query('SELECT who, diff FROM aud.trail')->fetch(PDO::FETCH_NUM), 'gravado com os nomes reais, no esquema');
        $read = $trail->recordsOf(AuditedAccount::class, '7');
        $this->assertCount(1, $read);
        $this->assertEquals('ana', $read[0]->actor);
        $this->assertEquals('Ana', $read[0]->newValue('name'));
    }

    private function testPdoAuditTrailRows(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql'));
        $trail = new PdoAuditTrail($pdo);

        // The JSON keeps the text readable and a float a float
        $trail->record(new ChangeRecord(AuditedAccount::class, 't', '1', ChangeOperation::Insert, ['city' => ['new' => 'São/Paulo'], 'amount' => ['new' => 1.0]], new DateTimeImmutable(self::AT), null, ['tenant' => 'açaí/1']));
        [$changes, $context] = $pdo->query("SELECT changes, context FROM audit_trail WHERE entity_id = '1'")->fetch(PDO::FETCH_NUM);
        $this->assertEquals('{"city":{"new":"São/Paulo"},"amount":{"new":1.0}}', $changes, 'JSON sem escapar acento nem barra, 1.0 como 1.0');
        $this->assertEquals('{"tenant":"açaí/1"}', $context);
        $read = $trail->recordsOf(AuditedAccount::class, '1')[0];
        $this->assertEquals(1.0, $read->newValue('amount'), 'um float volta float');
        $this->assertEquals(['tenant' => 'açaí/1'], $read->context);

        // Rows written by hand: an empty or a NULL context, an instant without microseconds
        $insert = $pdo->prepare('INSERT INTO audit_trail (audit_id, entity_class, table_name, entity_id, operation, changes, actor, context, occurred_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $row = fn(string $id, string $entity, string $operation, string $changes, ?string $context, string $at = self::AT) => $insert->execute([$id, AuditedAccount::class, 't', $entity, $operation, $changes, null, $context, $at]);
        $row('A1', '2', 'insert', '{"name":{"new":"a"}}', '');
        $row('A2', '3', 'insert', '{"name":{"new":"a"}}', null, '2026-12-08 10:00:00');
        $this->assertEquals([], $trail->recordsOf(AuditedAccount::class, '2')[0]->context, 'contexto vazio');
        $legacy = $trail->recordsOf(AuditedAccount::class, '3')[0];
        $this->assertEquals([], $legacy->context, 'contexto NULL');
        $this->assertEquals('2026-12-08 10:00:00.000000', $legacy->occurredAt->format('Y-m-d H:i:s.u'), 'instante sem microssegundos');
        $this->assertEquals('UTC', $legacy->occurredAt->getTimezone()->getName());

        // Rows that are not change records
        $row('B1', '4', 'upsert', '{"name":{"new":"a"}}', null);
        $row('B2', '5', 'insert', '"x"', null);
        $row('B3', '6', 'insert', '{"name":{"new":"a"}}', '"x"');
        $row('B4', '7', 'insert', '{not json', null);
        foreach (['4' => 'operação desconhecida', '5' => 'alterações que não são mapa', '6' => 'contexto que não é mapa'] as $id => $label) {
            $e = $this->assertThrows(RuntimeException::class, fn() => $trail->recordsOf(AuditedAccount::class, (string) $id), $label);
            $this->assertEquals('Audit trail row of ' . AuditedAccount::class . ' is not a change record.', $e->getMessage(), $label);
        }
        $e = $this->assertThrows(RuntimeException::class, fn() => $trail->recordsOf(AuditedAccount::class, '7'), 'JSON inválido');
        $this->assertEquals('An audit trail row holds invalid JSON.', $e->getMessage());
    }

    private function testInMemoryTrailReturnsLists(): void
    {
        $trail = new InMemoryAuditTrail();
        $at = new DateTimeImmutable(self::AT);
        foreach (['9', '1', '9', '1'] as $id) {
            $trail->record(new ChangeRecord(AuditedAccount::class, 't', $id, ChangeOperation::Insert, ['name' => ['new' => $id]], $at, null, []));
        }
        $this->assertEquals([0, 1], array_keys($trail->recordsOf(AuditedAccount::class, '1')), 'uma lista, mesmo quando os registros não são os primeiros');
    }

    private function testSameStoredValue(): void
    {
        $same = new \ReflectionMethod(PdoRepository::class, 'sameStoredValue');
        foreach ([
            [null, null, true], [null, '', false], ['', null, false], [null, 0, false], [0, null, false],
            [5, '5', true], ['5', '6', false], [1.5, '1.5', true], [true, '1', true],
            [[5], [5], true], [[5], 'Array', false], ['Array', [5], false],
        ] as [$a, $b, $expected]) {
            $this->assertEquals($expected, $same->invoke(null, $a, $b), var_export($a, true) . ' × ' . var_export($b, true));
        }
    }

    private function testSensitiveNames(): void
    {
        $policy = new SensitiveNamePolicy();
        foreach (['password_hash', 'passwordHash', 'PASSWORD', 'senhaAcesso', 'api-key', 'APIKey', 'reset_token', 'client_secret', 'chave_privada', 'pin2', 'mfaSecret', 'card.cvv', 'segredo', 'credenciais'] as $name) {
            $this->assertTrue($policy->isSensitiveName($name), "{$name}: sensível");
        }
        foreach (['content_hash', 'passenger', 'pinned', 'name', 'keyboard', 'api', 'private', 'tokenizer', 'document', ''] as $name) {
            $this->assertFalse($policy->isSensitiveName($name), "{$name}: não sensível");
        }
        $this->assertTrue($policy->isSensitiveColumn(AuditedUser::class, 'pw', 'senha'), 'pela propriedade');
        $this->assertTrue($policy->isSensitiveColumn(AuditedUser::class, 'senha', ''), 'pela coluna');
        $this->assertFalse($policy->isSensitiveValue('hunter2'), 'valores nunca');
        $this->assertTrue((new SensitiveNamePolicy(['cpf']))->isSensitiveName('cliente_cpf'), 'palavra a mais');
        $this->assertFalse($policy->isSensitiveName('cliente_cpf'), 'só na instância que a recebeu');
        $e = $this->assertThrows(InvalidArgumentException::class, fn() => new SensitiveNamePolicy(['Cpf']), 'palavra fora do formato');
        $this->assertEquals('A sensitive word must be lower-case letters; got "Cpf".', $e->getMessage());
        $this->assertThrows(InvalidArgumentException::class, fn() => new SensitiveNamePolicy([7]), 'palavra que não é texto');
        $this->assertThrows(InvalidArgumentException::class, fn() => new SensitiveNamePolicy(['cpf1']), 'palavra com dígito no fim');

        $this->assertTrue(RedactedValue::instance() === RedactedValue::instance(), 'uma instância');
        $this->assertEquals('{"$redacted":true}', json_encode(RedactedValue::instance()));
        $this->assertEquals('[redacted]', (string) RedactedValue::instance());

        // Mapping
        $base = EntityMapping::for(AuditedUser::class)->table('u')->id('id', IdStrategy::Assigned)->column('login')->column('document');
        $this->assertEquals(['document'], $base->audited(sensitive: ['document', 'document'])->getAuditSensitiveColumns(), 'repetido uma vez');
        $this->assertEquals(['document'], EntityMapping::fromAttributes(AuditedUser::class)->getAuditSensitiveColumns(), 'pelo atributo');
        $this->assertEquals(['document'], EntityMapping::fromAttributes(AuditedUser::class)->describe()['auditSensitive']);
        $this->assertFalse(isset($base->audited()->describe()['auditSensitive']), 'describe() sem a chave quando não há');
        $e = $this->assertThrows(EntityMappingException::class, fn() => $base->audited(['login'], ['login']), 'excluída e sensível');
        $this->assertEquals('"login" of ' . AuditedUser::class . ' is both excluded from the audit and sensitive: choose one.', $e->getMessage());
        $e = $this->assertThrows(EntityMappingException::class, fn() => $base->audited(sensitive: ['id'])->assertComplete(), 'identificador sensível');
        $this->assertEquals('The identifier of ' . AuditedUser::class . ' cannot be hidden in the audit: it is the key of every change record.', $e->getMessage());
        $e = $this->assertThrows(EntityMappingException::class, fn() => $base->audited(sensitive: ['nope'])->assertComplete(), 'nome desconhecido');
        $this->assertEquals('The audit sensitive name "nope" of ' . AuditedUser::class . ' is neither a mapped property nor a column.', $e->getMessage());
        $e = $this->assertThrows(EntityMappingException::class, fn() => $base->audited(sensitive: [''])->assertComplete(), 'nome vazio');
        $this->assertEquals('The audit sensitive names of ' . AuditedUser::class . ' must be property or column names; got string.', $e->getMessage());
    }

    private function testSensitiveData(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE aspec_audited_user (id INTEGER PRIMARY KEY, login TEXT NOT NULL, password_hash TEXT NOT NULL, document TEXT, notes TEXT)');
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql'));
        $trail = new PdoAuditTrail($pdo);
        $cpfLike = new class implements ISensitiveDataPolicy {
            public int $calls = 0;

            public function isSensitiveColumn(string $entityClass, string $column, string $property): bool
            {
                return false;
            }

            public function isSensitiveValue(mixed $value): bool
            {
                $this->calls++;
                if ($value === null) {
                    throw new \LogicException('never called with null');
                }

                return is_string($value) && preg_match('/^\d{3}\.\d{3}\.\d{3}-\d{2}$/', $value) === 1;
            }
        };
        $listened = [];
        $users = PdoRepository::forEntity($pdo, AuditedUser::class)->withAuditTrail($trail)->withSensitiveData($cpfLike)
            ->onChange(function (ChangeRecord $change) use (&$listened): void {
                $listened[] = $change;
            });
        $redacted = RedactedValue::instance();

        // Insert: the password by its name, the document by the mapping, NULL notes visible
        $user = new AuditedUser(1, 'ana', 'h1', '111');
        $users->put($user);
        [$insert] = $trail->recordsOf(AuditedUser::class, '1');
        $this->assertEquals(['id' => ['new' => 1], 'login' => ['new' => 'ana'], 'password_hash' => ['new' => $redacted], 'document' => ['new' => $redacted], 'notes' => ['new' => null]], $insert->changes, 'inserção');
        $this->assertTrue($insert->isRedacted('password_hash') && $insert->isRedacted('document'));
        $this->assertFalse($insert->isRedacted('login') || $insert->isRedacted('notes') || $insert->isRedacted('nope'));

        // Update of the password alone: recorded, both sides hidden
        $user->passwordHash = 'h2';
        $users->put($user);
        $update = $trail->recordsOf(AuditedUser::class, '1')[1];
        $this->assertEquals(ChangeOperation::Update, $update->operation);
        $this->assertEquals(['password_hash' => ['old' => $redacted, 'new' => $redacted]], $update->changes, 'a troca de senha aparece, sem os valores');

        // A document written in the notes: hidden by its value, the old value too
        $user->notes = 'hello';
        $users->put($user);
        $user->notes = '123.456.789-09';
        $users->put($user);
        $records = $trail->recordsOf(AuditedUser::class, '1');
        $this->assertEquals(['notes' => ['old' => null, 'new' => 'hello']], $records[2]->changes, 'texto comum visível');
        $this->assertEquals(['notes' => ['old' => $redacted, 'new' => $redacted]], $records[3]->changes, 'reconhecido pelo valor novo');
        $user->notes = 'bye';
        $users->put($user);
        $this->assertEquals(['notes' => ['old' => $redacted, 'new' => $redacted]], $trail->recordsOf(AuditedUser::class, '1')[4]->changes, 'reconhecido pelo valor antigo');
        $this->assertTrue($cpfLike->calls > 0, 'a política de valor foi consultada');
        $other = new AuditedUser(4, 'davi', 'h5');
        $users->put($other);
        $other->notes = '987.654.321-00';
        $users->put($other);
        $this->assertEquals(['notes' => ['old' => $redacted, 'new' => $redacted]], $trail->recordsOf(AuditedUser::class, '4')[1]->changes, 'antigo NULL, novo sensível');
        $listened = array_slice($listened, 0, -2);

        // Delete: the previous values, the sensitive ones hidden
        $users->forceRemove($user);
        $delete = $trail->recordsOf(AuditedUser::class, '1')[5];
        $this->assertEquals(['id' => ['old' => 1], 'login' => ['old' => 'ana'], 'password_hash' => ['old' => $redacted], 'document' => ['old' => $redacted], 'notes' => ['old' => 'bye']], $delete->changes, 'exclusão');

        // The listeners receive the same records; the table never holds a sensitive value
        $this->assertCount(6, $listened);
        $this->assertEquals($delete->changes, $listened[5]->changes);
        $stored = implode("\n", $pdo->query('SELECT changes FROM audit_trail')->fetchAll(PDO::FETCH_COLUMN));
        foreach (['h1', 'h2', '111', '123.456.789-09'] as $secret) {
            $this->assertFalse(str_contains($stored, $secret), "{$secret} nunca na tabela");
        }
        $this->assertTrue(str_contains($stored, '"password_hash":{"old":{"$redacted":true},"new":{"$redacted":true}}'), 'o marcador na tabela');

        // Without the value policy the notes are visible; replaceDefault drops the names, never the mapping
        $plainTrail = new InMemoryAuditTrail();
        $byNames = PdoRepository::forEntity($pdo, AuditedUser::class)->withAuditTrail($plainTrail);
        $byNames->put(new AuditedUser(2, 'bia', 'h3', '222', '123.456.789-09'));
        $this->assertEquals('123.456.789-09', $plainTrail->recordsOf(AuditedUser::class, '2')[0]->newValue('notes'), 'sem a política de valor');
        $this->assertTrue($plainTrail->recordsOf(AuditedUser::class, '2')[0]->isRedacted('password_hash'), 'o padrão de nomes vale sem configurar nada');
        $noNames = PdoRepository::forEntity($pdo, AuditedUser::class)->withAuditTrail($plainTrail)->withSensitiveData($cpfLike, replaceDefault: true);
        $noNames->put(new AuditedUser(3, 'caio', 'h4', '333', 'x'));
        $third = $plainTrail->recordsOf(AuditedUser::class, '3')[0];
        $this->assertEquals('h4', $third->newValue('password_hash'), 'replaceDefault tira o padrão de nomes');
        $this->assertTrue($third->isRedacted('document'), 'mas não o que o mapeamento declarou');

        // A plain entity with onChange(): the names apply to its records too
        $pdo->exec('CREATE TABLE plain_secret (id INTEGER PRIMARY KEY, name TEXT, api_token TEXT)');
        $plainMapping = EntityMapping::for(PlainAccount::class)->table('plain_secret')->id('id', IdStrategy::Assigned)->column('name')->column('balance', 'api_token');
        $seen = [];
        $plain = (new PdoRepository($pdo, $plainMapping))->onChange(function (ChangeRecord $change) use (&$seen): void {
            $seen[] = $change;
        });
        $plain->put(new PlainAccount(9, 'Zé', 5));
        $this->assertTrue($seen[0]->isRedacted('api_token'), 'entidade não auditada: o nome também esconde');
        $this->assertEquals('Zé', $seen[0]->newValue('name'));
    }

    private function testExample174BlocksAreTheSameInBothLanguages(): void
    {
        $root = dirname(__DIR__, 2);
        $english = ReadmeBlocks::of($root . '/docs/en/repositories/pdo-audit.md', '17.4');
        $portuguese = ReadmeBlocks::of($root . '/docs/pt-BR/repositories/pdo-audit.md', '17.4');
        $this->assertCount(1, $english, 'exemplo 17.4 em inglês');
        $this->assertCount(1, $portuguese, 'exemplo 17.4 em português');
        $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), 'o mesmo código nas duas línguas');
        $english = ReadmeBlocks::of($root . '/docs/en/repositories/pdo-audit.md', '17.5');
        $portuguese = ReadmeBlocks::of($root . '/docs/pt-BR/repositories/pdo-audit.md', '17.5');
        $this->assertCount(1, $english, 'exemplo 17.5 em inglês');
        $this->assertCount(1, $portuguese, 'exemplo 17.5 em português');
        $this->assertEquals(ReadmeBlocks::codeTokens($english[0]), ReadmeBlocks::codeTokens($portuguese[0]), '17.5: o mesmo código nas duas línguas');
        $class = (string) file_get_contents(dirname(__DIR__) . '/Support/ReadmeProjectMember.php');
        $this->assertTrue(str_contains(str_replace('ReadmeProjectMember', 'ProjectMember', $class), substr($english[0], 0, (int) strpos($english[0], "\n}\n") + 2)), '17.5: a classe do teste é a do exemplo');
    }

    private function testExample175RunsAsWritten(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE project_member (id INTEGER PRIMARY KEY AUTOINCREMENT, project_id INTEGER NOT NULL, user_id INTEGER NOT NULL, role TEXT NOT NULL, CONSTRAINT uq_project_member UNIQUE (project_id, user_id))');
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql'));
        $trail = new PdoAuditTrail($pdo);

        // --- bloco (a classe é ReadmeProjectMember) ---
        $members = PdoRepository::forEntity($pdo, ReadmeProjectMember::class)
            ->withAuditTrail($trail, new StaticAuditActorProvider('ana.lima'));

        $link = new ReadmeProjectMember(projectId: 7, userId: 42, role: 'editor');
        $members->put($link);
        $link->role = 'owner';
        $members->put($link);
        $members->remove($link);

        ob_start();
        foreach ($trail->recordsOf(ReadmeProjectMember::class, (string) $link->getEntityId()) as $change) {
            echo $change->operation->value, ': ', implode(', ', $change->columns()), PHP_EOL;
        }
        $output = (string) ob_get_clean();

        $this->assertEquals('insert: id, project_id, user_id, role' . PHP_EOL . 'update: role' . PHP_EOL . 'delete: id, project_id, user_id, role' . PHP_EOL, $output, 'a saída do exemplo 17.5');
        $this->assertEquals('editor', $trail->recordsOf(ReadmeProjectMember::class, (string) $link->getEntityId())[1]->oldValue('role'));
        $this->assertEquals(0, (int) $pdo->query('SELECT COUNT(*) FROM project_member')->fetchColumn(), 'o vínculo foi desfeito');
    }

    private function testExample174RunsAsWritten(): void
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE customer (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL, password_hash TEXT NOT NULL)');
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql'));

        // --- bloco (a classe é ReadmeAuditedCustomer) ---
        $trail = new PdoAuditTrail($pdo);
        $customers = PdoRepository::forEntity($pdo, ReadmeAuditedCustomer::class)
            ->withAuditTrail($trail, new StaticAuditActorProvider('ana.lima', ['tenant' => 'acme']));

        $customer = new ReadmeAuditedCustomer('Ana', 'ana@example.com', 'x1');
        $customers->put($customer);
        $customer->email = 'ana@acme.test';
        $customer->passwordHash = 'x2';
        $customers->put($customer);
        $customers->put($customer);

        ob_start();
        foreach ($trail->recordsOf(ReadmeAuditedCustomer::class, (string) $customer->getEntityId()) as $change) {
            echo $change->operation->value, ': ', implode(', ', $change->columns()), PHP_EOL;
        }
        $output = (string) ob_get_clean();

        $this->assertEquals('insert: id, name, email, password_hash' . PHP_EOL . 'update: email, password_hash' . PHP_EOL, $output, 'a saída do exemplo');
        $this->assertEquals('ana@example.com', $change->oldValue('email'));
        $this->assertTrue($change->isRedacted('password_hash'));
        $this->assertTrue($change->newValue('password_hash') instanceof RedactedValue);
        $this->assertEquals('ana.lima', $change->actor);
        $this->assertEquals('x2', $pdo->query('SELECT password_hash FROM customer')->fetchColumn(), 'a senha gravou, fora da trilha');
        $this->assertFalse(str_contains(implode('', $pdo->query('SELECT changes FROM audit_trail')->fetchAll(PDO::FETCH_COLUMN)), 'x1'), 'o valor da senha nunca na trilha');
    }

    /**
     * A database with the tables of the module and the repository of AuditedAccount (clock fixed).
     *
     * @return array{0: PDO, 1: PdoRepository, 2: InMemoryAuditTrail}
     */
    private function bench(): array
    {
        if ($this->target !== null) {
            $pdo = $this->target;
            $this->dropTables($pdo);
        } else {
            $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        [$auto, $instant] = match ($this->family) {
            'pgsql' => ['SERIAL PRIMARY KEY', 'TIMESTAMP'],
            'mysql' => ['INTEGER AUTO_INCREMENT PRIMARY KEY', 'DATETIME'],
            default => ['INTEGER PRIMARY KEY AUTOINCREMENT', 'TEXT'],
        };
        $pdo->exec("CREATE TABLE aspec_audited_account (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL, balance INTEGER NOT NULL, secret_hash VARCHAR(100), deleted_at {$instant})");
        $pdo->exec('CREATE TABLE aspec_plain_account (id INTEGER PRIMARY KEY, name VARCHAR(100) NOT NULL, balance INTEGER NOT NULL)');
        $pdo->exec("CREATE TABLE aspec_audited_invoice (id {$auto}, number VARCHAR(100) NOT NULL)");
        $pdo->exec("CREATE TABLE aspec_audited_invoice_line (id {$auto}, invoice_id INTEGER, sku VARCHAR(100) NOT NULL)");
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql'));
        $accounts = PdoRepository::forEntity($pdo, AuditedAccount::class)->withClock(static fn(): DateTimeImmutable => new DateTimeImmutable(self::AT));

        return [$pdo, $accounts, new InMemoryAuditTrail()];
    }

    private function dropTables(PDO $pdo): void
    {
        foreach (['aspec_audited_account', 'aspec_plain_account', 'aspec_audited_invoice_line', 'aspec_audited_invoice', 'audit_trail'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    /**
     * A connection from ASPEC_PDO_<FAMILY>_DSN/_USER/_PASSWORD, with native types (MySQL and MariaDB
     * without emulated prepares, so that integers come back as integers, as from the other drivers).
     */
    private function connectFromEnvironment(string $family): ?PDO
    {
        $prefix = 'ASPEC_PDO_' . strtoupper($family);
        $dsn = getenv($prefix . '_DSN');
        $driver = $family === 'mariadb' ? 'mysql' : $family;
        if ($dsn === false || $dsn === '' || !extension_loaded('pdo_' . $driver)) {
            return null;
        }
        $user = getenv($prefix . '_USER');
        $password = getenv($prefix . '_PASSWORD');
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if ($driver === 'mysql') {
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
        }

        return new PDO($dsn, $user === false ? null : $user, $password === false ? null : $password, $options);
    }

    private function lines(PDO $pdo): PdoRepository
    {
        return PdoRepository::forEntity($pdo, AuditedInvoiceLine::class);
    }

    private function count(PDO $pdo, string $table): int
    {
        return (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private function scalar(PDO $pdo, string $sql): mixed
    {
        return $pdo->query($sql)->fetchColumn();
    }
}
