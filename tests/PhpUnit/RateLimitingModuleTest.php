<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\PhpUnit;

use Antevemus\ASpecification\Tests\Unit\Module54_RateLimitingTest;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * RateLimitingModuleTest - PHPUnit bridge over Module 54 (rate limiting per operation: the rule, the policy, the key under
 * an HMAC, the counters in memory and over PDO with an atomic conditional increment, the verifier in two phases, the policy
 * from the rule catalog, the concurrency proof with its negative control; 2.19.0, forward 069).
 *
 * Runs Module54_RateLimitingTest, the suite also registered in `tests/run_all.php`, through `vendor/bin/phpunit`,
 * forwarding its assertion count, in the shape of DocumentMatrixStateModuleTest (Module 53).
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\PhpUnit
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RateLimitingModuleTest extends TestCase
{
    public function testModule54RateLimitingPasses(): void
    {
        $suite = new Module54_RateLimitingTest();

        try {
            $suite->run();
        } catch (Throwable $e) {
            $this->addToAssertionCount($suite->getAssertionCount());
            self::fail(sprintf(
                '%s failed after %d assertions: %s at %s:%d',
                Module54_RateLimitingTest::class,
                $suite->getAssertionCount(),
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ));
        }

        $this->addToAssertionCount($suite->getAssertionCount());
        self::assertGreaterThan(0, $suite->getAssertionCount(), 'Module 54 ran without asserting anything');
    }
}
