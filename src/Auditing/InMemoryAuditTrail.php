<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * InMemoryAuditTrail - The Change Records Kept in the Process
 *
 * Since 2.20.0 (forward 070, D6): the reference implementation of IAuditTrail, for tests and
 * inspection. It is not transactional: a record of a write that is rolled back stays here (use
 * PdoAuditTrail on the repository's connection when the trail must follow the transaction).
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class InMemoryAuditTrail implements IReadableAuditTrail
{
    /** @var list<ChangeRecord> */
    private array $records = [];

    public function record(ChangeRecord $change): void
    {
        $this->records[] = $change;
    }

    /**
     * Every record, in recording order.
     *
     * @return list<ChangeRecord>
     */
    public function records(): array
    {
        return $this->records;
    }

    /**
     * The records of one row, oldest first (same instant: recording order).
     *
     * @param class-string $entityClass
     * @return list<ChangeRecord>
     */
    public function recordsOf(string $entityClass, string $entityId): array
    {
        $records = array_filter(
            $this->records,
            static fn(ChangeRecord $r): bool => $r->entityClass === $entityClass && $r->entityId === $entityId
        );
        // Oldest first, as a list; records of the same instant keep their recording order (usort is stable)
        usort($records, static fn(ChangeRecord $a, ChangeRecord $b): int => $a->occurredAt <=> $b->occurredAt);

        return $records;
    }

    /** Forgets every record. */
    public function clear(): void
    {
        $this->records = [];
    }
}
