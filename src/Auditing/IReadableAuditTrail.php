<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * IReadableAuditTrail - A Trail That Gives Its Records Back
 *
 * Since 2.20.0 (forward 070, D6): what a screen that shows the history of a row, and the contract
 * battery, need. Both implementations of the library are readable.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IReadableAuditTrail extends IAuditTrail
{
    /**
     * The records of one row, oldest first.
     *
     * @param class-string $entityClass
     * @return list<ChangeRecord>
     */
    public function recordsOf(string $entityClass, string $entityId): array;
}
