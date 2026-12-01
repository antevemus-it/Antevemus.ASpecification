<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting\Exceptions;

use Antevemus\ASpecification\RateLimiting\RateLimitDecision;
use InvalidArgumentException;
use RuntimeException;

/**
 * RateLimitExceededException - An Operation Refused by a Rate Limit
 *
 * Thrown by RateLimiter::checkOrThrow() (2.19.0, forward 069, D5). It carries the decision (the policy, the rule that
 * refused, the limit, the window, the count, the retry delay), never a value of a partition: the key of a counter is a
 * hash, and the context is not part of the decision. An HTTP adapter answers 429 with `Retry-After` from
 * getRetryAfterSeconds() (null for a ban, or when the store failed under a policy that denies).
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RateLimitExceededException extends RuntimeException
{
    /**
     * @param RateLimitDecision $decision A denial
     * @throws InvalidArgumentException When the decision allows
     */
    public function __construct(private readonly RateLimitDecision $decision)
    {
        if ($decision->allowed) {
            throw new InvalidArgumentException(sprintf('A RateLimitExceededException needs a denial; the decision of policy "%s" allows.', $decision->policy));
        }
        parent::__construct(match (true) {
            $decision->storeFailed => sprintf('Rate limit of policy "%s" could not be checked: the store failed and the policy denies on a store failure.', $decision->policy),
            $decision->retryAfterSeconds === null => sprintf('Rate limit exceeded: policy "%s", rule "%s" bans the operation (limit 0).', $decision->policy, (string) $decision->rule),
            default => sprintf(
                'Rate limit exceeded: policy "%s", rule "%s" (%d per %d s, %d counted); retry after %d s.',
                $decision->policy,
                (string) $decision->rule,
                (int) $decision->limit,
                (int) $decision->windowSeconds,
                (int) $decision->current,
                $decision->retryAfterSeconds
            ),
        });
    }

    /** The denial. */
    public function getDecision(): RateLimitDecision
    {
        return $this->decision;
    }

    /** Seconds until the window of the rule that refused turns; null for a ban or a failed store. */
    public function getRetryAfterSeconds(): ?int
    {
        return $this->decision->retryAfterSeconds;
    }
}
