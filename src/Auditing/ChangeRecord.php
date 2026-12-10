<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * ChangeRecord - One Write of One Row, Column by Column
 *
 * Since 2.20.0 (forward 070, D2). The values are the ones of the columns in the database (as the
 * driver returns them; a LOB stream is read into a string), so the trail does not depend on the PHP
 * model. On an Insert each change has only 'new'; on a Delete only 'old'; on an Update both, and only
 * for the columns that changed. Columns excluded by #[Audited(exclude: ...)] never appear.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class ChangeRecord
{
    /**
     * @param class-string $entityClass Mapped entity class
     * @param string $table Table of the row
     * @param string $entityId Text of the identifier, as stored
     * @param ChangeOperation $operation Insert, Update or Delete
     * @param array<string, array{old?: mixed, new?: mixed}> $changes Column => old and/or new value
     * @param DateTimeImmutable $occurredAt Instant of the write (the repository's clock)
     * @param string|null $actor Who wrote, from the IAuditActorProvider (null when unknown)
     * @param array<string, string> $context Context of the write (tenant, request, ...), from the provider
     * @throws InvalidArgumentException When the identifier is empty, there is no change, or a change does not fit the operation
     */
    public function __construct(
        public string $entityClass,
        public string $table,
        public string $entityId,
        public ChangeOperation $operation,
        public array $changes,
        public DateTimeImmutable $occurredAt,
        public ?string $actor = null,
        public array $context = []
    ) {
        if ($entityId === '') {
            throw new InvalidArgumentException('A change record needs the identifier of the row.');
        }
        if ($changes === []) {
            throw new InvalidArgumentException('A change record needs at least one changed column.');
        }
        foreach ($changes as $column => $change) {
            if (!is_string($column) || !is_array($change)) {
                throw new InvalidArgumentException('The changes of a record are column => [old, new] pairs.');
            }
            $valid = match ($operation) {
                ChangeOperation::Insert => array_keys($change) === ['new'],
                ChangeOperation::Delete => array_keys($change) === ['old'],
                ChangeOperation::Update => array_keys($change) === ['old', 'new'],
            };
            if (!$valid) {
                throw new InvalidArgumentException(sprintf('The change of column "%s" does not fit an %s (insert: new; delete: old; update: old and new).', $column, $operation->value));
            }
        }
        foreach ($context as $key => $value) {
            if (!is_string($key) || !is_string($value)) {
                throw new InvalidArgumentException('The context of a change record is a map of strings.');
            }
        }
    }

    /**
     * The value of a column before the write (null when the operation has none, or it was NULL).
     */
    public function oldValue(string $column): mixed
    {
        return $this->changes[$column]['old'] ?? null;
    }

    /**
     * The value of a column after the write (null when the operation has none, or it is NULL).
     */
    public function newValue(string $column): mixed
    {
        return $this->changes[$column]['new'] ?? null;
    }

    /**
     * True when the values of the column were left out of the record (a sensitive column, since 2.20.0
     * D11): the column changed, and oldValue()/newValue() give RedactedValue instead of what it held.
     */
    public function isRedacted(string $column): bool
    {
        $change = $this->changes[$column] ?? [];

        return ($change['old'] ?? null) instanceof RedactedValue || ($change['new'] ?? null) instanceof RedactedValue;
    }

    /**
     * The changed columns, in record order.
     *
     * @return list<string>
     */
    public function columns(): array
    {
        return array_keys($this->changes);
    }
}
