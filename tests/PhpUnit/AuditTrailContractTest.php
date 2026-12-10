<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Auditing\InMemoryAuditTrail;
use Antevemus\ASpecification\Auditing\IReadableAuditTrail;
use Antevemus\ASpecification\Auditing\Testing\AuditTrailContractTestCase;

/**
 * The contract battery of the audit trail against the in-memory reference (2.20.0, forward 070).
 *
 * @version 2.20.0
 */
final class AuditTrailContractTest extends AuditTrailContractTestCase
{
    protected function createTrail(): IReadableAuditTrail
    {
        return new InMemoryAuditTrail();
    }
}
