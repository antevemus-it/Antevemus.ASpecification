<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Tests\Unit\Module51_RuleStateAndCatalogVersionTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * RuleStateAndCatalogVersionModuleTest - PHPUnit bridge over Module 51 (the state of a rule: on, off or missing; the label
 * of a document group; the version of the catalog read once per window; 2.17.0, forward 066).
 *
 * Runs Module51_RuleStateAndCatalogVersionTest, the suite also registered in `tests/run_all.php`, through
 * `vendor/bin/phpunit`, forwarding its assertion count, in the shape of OutboxLockAndRetentionModuleTest (Module 50).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\PhpUnit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RuleStateAndCatalogVersionModuleTest extends TestCase
{
    public function testModule51RuleStateAndCatalogVersionPasses(): void
    {
        $suite = new Module51_RuleStateAndCatalogVersionTest();

        try {
            $suite->run();
        } catch (Throwable $e) {
            $this->addToAssertionCount($suite->getAssertionCount());
            self::fail(sprintf(
                '%s failed after %d assertions: %s at %s:%d',
                Module51_RuleStateAndCatalogVersionTest::class,
                $suite->getAssertionCount(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }

        $this->addToAssertionCount($suite->getAssertionCount());
        self::assertGreaterThan(0, $suite->getAssertionCount(), 'Module 51 ran without asserting anything');
    }
}
