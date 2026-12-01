<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting\Exceptions;

use RuntimeException;

/**
 * RateLimitConfigurationException - A Policy That Cannot Be Applied as Configured
 *
 * Thrown before any counter is read or written (2.19.0, forward 069, D2, D6): a rule whose partition the context does
 * not carry, a rule of the catalog switched on without its limit (`int_value`) or without its window
 * (`window_seconds`), a limit or a window out of range. Never a default value, never a rule skipped in silence: the
 * caller refuses the operation and logs it. The message names the policy, the rule, the partition or the rule type,
 * never a value of a partition.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class RateLimitConfigurationException extends RuntimeException
{
}
