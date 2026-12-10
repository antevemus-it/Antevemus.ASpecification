<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Auditing\IReadableAuditTrail;
use Antevemus\ASpecification\Auditing\PdoAuditTrail;
use Antevemus\ASpecification\Auditing\Testing\AuditTrailContractTestCase;
use PDO;

/**
 * The contract battery of the audit trail against PdoAuditTrail over SQLite, on the reference DDL
 * (2.20.0, forward 070).
 *
 * @version 2.20.0
 */
final class PdoAuditTrailContractTest extends AuditTrailContractTestCase
{
    protected function createTrail(): IReadableAuditTrail
    {
        $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/resources/sql/audit_trail.ansi.sql'));

        return new PdoAuditTrail($pdo);
    }
}
