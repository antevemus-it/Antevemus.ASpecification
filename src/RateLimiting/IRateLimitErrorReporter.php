<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Throwable;

/**
 * IRateLimitErrorReporter - Where a Store That Failed Is Reported
 *
 * When the store of a RateLimiter fails, the decision follows the onStoreFailure of the policy, and the failure is
 * always handed here (2.19.0, forward 069, D5), in the shape of IFeatureFlagErrorReporter (2.1.0): a failure that lets
 * a request through, or refuses it, is never silent. Plug a logger (a PSR-3 adapter belongs to the application: the
 * library has no runtime dependency for it). An exception thrown by the reporter itself is ignored, so a broken logger
 * never changes a decision.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IRateLimitErrorReporter
{
    /**
     * Reports a failure of the store.
     *
     * @param string $policy Name of the policy being checked when it happened
     * @param Throwable $error The failure (a RateLimitStoreException carries no driver message and no key)
     */
    public function report(string $policy, Throwable $error): void;
}
