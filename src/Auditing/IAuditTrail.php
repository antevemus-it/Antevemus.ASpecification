<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * IAuditTrail - Where the Change Records Go
 *
 * Since 2.20.0 (forward 070, D6). PdoRepository calls record() inside the transaction of the write, so
 * a trail on the same connection (PdoAuditTrail over the repository's PDO) is rolled back with the
 * write. An exception from record() rolls the write back: no write of an audited entity is kept
 * without its record. The public battery is Auditing\Testing\AuditTrailContractTestCase.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IAuditTrail
{
    /**
     * Stores one change record.
     */
    public function record(ChangeRecord $change): void;
}
