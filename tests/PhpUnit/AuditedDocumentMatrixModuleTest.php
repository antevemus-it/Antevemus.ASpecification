<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Tests\Unit\Module52_AuditedDocumentMatrixTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * AuditedDocumentMatrixModuleTest - PHPUnit bridge over Module 52 (audited, versioned writes to the document
 * requirement matrix; 2.17.0, forward 067).
 *
 * Runs Module52_AuditedDocumentMatrixTest, the suite also registered in `tests/run_all.php`, through
 * `vendor/bin/phpunit`, forwarding its assertion count, in the shape of OutboxLockAndRetentionModuleTest (Module 50).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\PhpUnit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class AuditedDocumentMatrixModuleTest extends TestCase
{
    public function testModule52AuditedDocumentMatrixPasses(): void
    {
        $suite = new Module52_AuditedDocumentMatrixTest();

        try {
            $suite->run();
        } catch (Throwable $e) {
            $this->addToAssertionCount($suite->getAssertionCount());
            self::fail(sprintf(
                '%s failed after %d assertions: %s at %s:%d',
                Module52_AuditedDocumentMatrixTest::class,
                $suite->getAssertionCount(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }

        $this->addToAssertionCount($suite->getAssertionCount());
        self::assertGreaterThan(0, $suite->getAssertionCount(), 'Module 52 ran without asserting anything');
    }
}
