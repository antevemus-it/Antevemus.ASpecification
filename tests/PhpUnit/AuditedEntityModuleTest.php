<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Tests\Unit\Module55_AuditedEntityTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * AuditedEntityModuleTest - PHPUnit bridge over Module 55 (audited entities in PdoRepository: #[Audited], the change
 * records of every write path, the trail in memory and over PDO, onChange(); 2.20.0, forward 070).
 *
 * Runs Module55_AuditedEntityTest, the suite also registered in `tests/run_all.php`, through `vendor/bin/phpunit`,
 * forwarding its assertion count, in the shape of RateLimitingModuleTest (Module 54).
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\PhpUnit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class AuditedEntityModuleTest extends TestCase
{
    public function testModule55AuditedEntityPasses(): void
    {
        $suite = new Module55_AuditedEntityTest();

        try {
            $suite->run();
        } catch (Throwable $e) {
            $this->addToAssertionCount($suite->getAssertionCount());
            self::fail(sprintf(
                '%s failed after %d assertions: %s at %s:%d',
                Module55_AuditedEntityTest::class,
                $suite->getAssertionCount(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }

        $this->addToAssertionCount($suite->getAssertionCount());
        self::assertGreaterThan(0, $suite->getAssertionCount(), 'Module 55 ran without asserting anything');
    }
}
