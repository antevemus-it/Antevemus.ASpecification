<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing\Testing;

use Antevemus\ASpecification\Auditing\ChangeOperation;
use Antevemus\ASpecification\Auditing\ChangeRecord;
use Antevemus\ASpecification\Auditing\RedactedValue;
use Antevemus\ASpecification\Auditing\IReadableAuditTrail;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

/**
 * AuditTrailContractTestCase - The Contract Battery of IReadableAuditTrail
 *
 * Since 2.20.0 (forward 070, D6), in the mould of the messaging battery (064): a trail of an
 * application or a satellite extends it, implements createTrail() with an empty trail, and runs the
 * same tests the library runs against InMemoryAuditTrail and PdoAuditTrail. A record comes back as it
 * was given (operation, every value with its type for strings, integers, null and bytes that are not
 * UTF-8, actor, context, instant to the microsecond), oldest first, and only for its row.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing\Testing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
abstract class AuditTrailContractTestCase extends TestCase
{
    /** An empty trail, ready to record. */
    abstract protected function createTrail(): IReadableAuditTrail;

    final public function testARecordComesBackAsGiven(): void
    {
        $trail = $this->createTrail();
        $given = new ChangeRecord(
            'App\\Account',
            'account',
            '42',
            ChangeOperation::Update,
            ['name' => ['old' => 'Ana', 'new' => 'Ana Lima'], 'balance' => ['old' => 10, 'new' => null], 'note' => ['old' => 'ação ✓', 'new' => "\xff\x00\xfe"], 'pin' => ['old' => RedactedValue::instance(), 'new' => RedactedValue::instance()]],
            new DateTimeImmutable('2026-12-08 10:00:00.123456', new DateTimeZone('UTC')),
            'ana.lima',
            ['tenant' => 'acme', 'request' => 'r-1']
        );
        $trail->record($given);

        $records = $trail->recordsOf('App\\Account', '42');
        self::assertCount(1, $records);
        $back = $records[0];
        self::assertSame(ChangeOperation::Update, $back->operation);
        self::assertSame('account', $back->table);
        self::assertSame($given->changes, $back->changes, 'every value, with its type, and the marker of a sensitive column');
        self::assertTrue($back->isRedacted('pin'), 'a sensitive column comes back redacted');
        self::assertFalse($back->isRedacted('note'), 'and only that one');
        self::assertSame('ana.lima', $back->actor);
        self::assertSame(['tenant' => 'acme', 'request' => 'r-1'], $back->context);
        self::assertSame('2026-12-08 10:00:00.123456', $back->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'));
    }

    final public function testEveryOperationAndAnEmptyActor(): void
    {
        $trail = $this->createTrail();
        $at = new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC'));
        $trail->record(new ChangeRecord('App\\Account', 'account', '7', ChangeOperation::Insert, ['id' => ['new' => 7]], $at));
        $trail->record(new ChangeRecord('App\\Account', 'account', '7', ChangeOperation::Delete, ['id' => ['old' => 7]], $at->modify('+1 second')));

        $records = $trail->recordsOf('App\\Account', '7');
        self::assertSame([ChangeOperation::Insert, ChangeOperation::Delete], array_map(static fn(ChangeRecord $r): ChangeOperation => $r->operation, $records));
        self::assertNull($records[0]->actor);
        self::assertSame([], $records[0]->context);
        self::assertSame(['id' => ['old' => 7]], $records[1]->changes);
    }

    final public function testRecordsComeOldestFirstAndOnlyForTheirRow(): void
    {
        $trail = $this->createTrail();
        $at = new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC'));
        foreach ([3, 1, 2] as $second) {
            $trail->record(new ChangeRecord('App\\Account', 'account', '1', ChangeOperation::Update, ['n' => ['old' => $second - 1, 'new' => $second]], $at->modify("+{$second} seconds")));
        }
        $trail->record(new ChangeRecord('App\\Account', 'account', '2', ChangeOperation::Insert, ['n' => ['new' => 9]], $at));
        $trail->record(new ChangeRecord('App\\Other', 'other', '1', ChangeOperation::Insert, ['n' => ['new' => 8]], $at));

        $records = $trail->recordsOf('App\\Account', '1');
        self::assertSame([1, 2, 3], array_map(static fn(ChangeRecord $r): mixed => $r->newValue('n'), $records), 'oldest first');
        self::assertCount(1, $trail->recordsOf('App\\Account', '2'));
        self::assertCount(1, $trail->recordsOf('App\\Other', '1'));
        self::assertSame([], $trail->recordsOf('App\\Account', '3'));
    }

    final public function testRecordsOfTheSameInstantKeepTheirRecordingOrder(): void
    {
        $trail = $this->createTrail();
        $at = new DateTimeImmutable('2026-12-08 10:00:00', new DateTimeZone('UTC'));
        foreach (range(1, 5) as $n) {
            $trail->record(new ChangeRecord('App\\Account', 'account', '1', ChangeOperation::Update, ['n' => ['old' => $n - 1, 'new' => $n]], $at));
        }

        self::assertSame([1, 2, 3, 4, 5], array_map(static fn(ChangeRecord $r): mixed => $r->newValue('n'), $trail->recordsOf('App\\Account', '1')));
    }
}
