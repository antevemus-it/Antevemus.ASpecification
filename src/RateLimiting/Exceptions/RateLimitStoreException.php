<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting\Exceptions;

use RuntimeException;

/**
 * RateLimitStoreException - Storage Failure of the Counters of a Rate Limit
 *
 * A statement of PdoRateLimitStore that failed (2.19.0, forward 069, D4), or a store of another kind that could not
 * read or write a counter (a store outside the library throws it too). The SQLSTATE and the driver code are kept apart;
 * the message names the operation and the table, never the message of the driver nor the key of the counter, in the
 * convention of the stores of the outboxes. The RateLimiter catches it, reports it and decides by the onStoreFailure
 * of the policy.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class RateLimitStoreException extends RuntimeException
{
    /**
     * @param string $message Message without driver text and without the key
     * @param string|null $sqlState SQLSTATE reported by the driver, when any
     * @param string|null $driverCode Driver-specific error code, when any
     */
    public function __construct(
        string $message,
        private readonly ?string $sqlState = null,
        private readonly ?string $driverCode = null
    ) {
        parent::__construct($message);
    }

    /** SQLSTATE reported by the driver, when any. */
    public function getSqlState(): ?string
    {
        return $this->sqlState;
    }

    /** Driver-specific error code (errorInfo()[1]), when any. */
    public function getDriverCode(): ?string
    {
        return $this->driverCode;
    }

    /** True when the driver reported an integrity constraint violation (SQLSTATE class 23). */
    public function isIntegrityViolation(): bool
    {
        return $this->sqlState !== null && str_starts_with($this->sqlState, '23');
    }
}
