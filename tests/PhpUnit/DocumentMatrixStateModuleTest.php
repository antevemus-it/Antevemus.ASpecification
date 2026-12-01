<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Tests\Unit\Module53_DocumentMatrixStateTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * DocumentMatrixStateModuleTest - PHPUnit bridge over Module 53 (the state of the document requirement matrix: required,
 * switched off or not configured; the cache that keeps every capability of the catalog; 2.18.0, forward 068).
 *
 * Runs Module53_DocumentMatrixStateTest, the suite also registered in `tests/run_all.php`, through `vendor/bin/phpunit`,
 * forwarding its assertion count, in the shape of RuleStateAndCatalogVersionModuleTest (Module 51).
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\PhpUnit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class DocumentMatrixStateModuleTest extends TestCase
{
    public function testModule53DocumentMatrixStatePasses(): void
    {
        $suite = new Module53_DocumentMatrixStateTest();

        try {
            $suite->run();
        } catch (Throwable $e) {
            $this->addToAssertionCount($suite->getAssertionCount());
            self::fail(sprintf(
                '%s failed after %d assertions: %s at %s:%d',
                Module53_DocumentMatrixStateTest::class,
                $suite->getAssertionCount(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }

        $this->addToAssertionCount($suite->getAssertionCount());
        self::assertGreaterThan(0, $suite->getAssertionCount(), 'Module 53 ran without asserting anything');
    }
}
