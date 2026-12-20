<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Resolution\HttpDataSource;
use Antevemus\ASpecification\Tests\Unit\Module56_PersistentConnectionsTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * PersistentConnectionsModuleTest - PHPUnit bridge over Module 56 (the persistent connections of HttpDataSource;
 * 2.21.0, forward 071).
 *
 * Runs Module56_PersistentConnectionsTest, the suite also registered in `tests/run_all.php`, through
 * `vendor/bin/phpunit`, forwarding its assertion count, in the shape of AuditedEntityModuleTest (Module 55). The
 * module proves the reuse from PHP 8.5 on and, below it, that the option changes nothing; the second test makes
 * that visible in the report: skipped below PHP 8.5.
 *
 * @version    2.21.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\PhpUnit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class PersistentConnectionsModuleTest extends TestCase
{
    public function testModule56PersistentConnectionsPasses(): void
    {
        $suite = new Module56_PersistentConnectionsTest();

        try {
            $suite->run();
        } catch (Throwable $e) {
            $this->addToAssertionCount($suite->getAssertionCount());
            self::fail(sprintf(
                '%s failed after %d assertions: %s at %s:%d',
                Module56_PersistentConnectionsTest::class,
                $suite->getAssertionCount(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }

        $this->addToAssertionCount($suite->getAssertionCount());
        self::assertGreaterThan(0, $suite->getAssertionCount(), 'Module 56 ran without asserting anything');
    }

    public function testReuseIsProvedOnThisRuntime(): void
    {
        if (!HttpDataSource::supportsPersistentConnections()) {
            self::markTestSkipped('PHP ' . PHP_VERSION . ': persistent connections exist from PHP 8.5 on; Module 56 proved here that the option changes nothing.');
        }
        self::assertTrue(function_exists('curl_share_init_persistent'));
    }
}
