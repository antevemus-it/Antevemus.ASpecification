<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

/**
 * RateLimitStoreFailure - What a Policy Answers When Its Store Fails
 *
 * Every RateLimitPolicy names it, with no default (2.19.0, forward 069, D1): a login or a paid lookup denies when the
 * counters cannot be read or written (Deny), a public read page may let the request through (Allow). Either way the
 * failure is handed to the IRateLimitErrorReporter of the RateLimiter, and the decision says that the store failed
 * (RateLimitDecision::$storeFailed), so a failure of the store never becomes a denial by mistake under Allow, nor a
 * silent pass under Deny.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
enum RateLimitStoreFailure: string
{
    /** The operation is refused: the decision is a denial without a rule (fail closed). */
    case Deny = 'deny';

    /** The operation goes on: the decision is allowed without figures (fail open). */
    case Allow = 'allow';
}
