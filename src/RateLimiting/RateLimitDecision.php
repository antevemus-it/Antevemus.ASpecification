<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use InvalidArgumentException;

/**
 * RateLimitDecision - Whether an Operation Goes On, and the Figures of the Rule That Decided
 *
 * What every call of RateLimiter answers (2.19.0, forward 069, D5):
 * - `allowed`, and `policy`, the name of the policy;
 * - `rule`, `limit`, `windowSeconds`, `current` and `remaining`, the figures of one rule: the rule that refused, on a
 *   denial; on an allowed decision, the rule with the fewest operations left (ties: the first of the policy), so that an
 *   HTTP adapter can send them as headers. All null when no rule limits (every rule switched off) or the store failed;
 * - `retryAfterSeconds`, on a denial by a rule: the seconds until the window of that rule turns (>= 1); null on a ban
 *   (limit 0), on an allowed decision and when the store failed;
 * - `inactiveRules`, the names of the rules of the policy switched off, which did not limit;
 * - `storeFailed`, true when the store failed and the decision is the onStoreFailure of the policy.
 *
 * `remaining` is `max(0, limit - current)`. The decision never carries a value of a partition.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class RateLimitDecision
{
    /** Operations left in the window of `rule` (`max(0, limit - current)`); null without figures. */
    public ?int $remaining;

    /** @var list<string> Names of the rules of the policy switched off */
    public array $inactiveRules;

    /**
     * @param bool $allowed Whether the operation goes on
     * @param string $policy Name of the policy
     * @param string|null $rule The rule of the figures (null = no figures)
     * @param int|null $limit Its limit
     * @param int|null $windowSeconds Its window
     * @param int|null $current Operations counted in its current window
     * @param int|null $retryAfterSeconds Seconds until its window turns, on a denial that is not a ban
     * @param list<string> $inactiveRules Names of the rules switched off
     * @param bool $storeFailed Whether the store failed
     * @throws InvalidArgumentException When the figures are inconsistent
     */
    public function __construct(
        public bool $allowed,
        public string $policy,
        public ?string $rule = null,
        public ?int $limit = null,
        public ?int $windowSeconds = null,
        public ?int $current = null,
        public ?int $retryAfterSeconds = null,
        array $inactiveRules = [],
        public bool $storeFailed = false
    ) {
        $figures = [$rule !== null, $limit !== null, $windowSeconds !== null, $current !== null];
        if (count(array_unique($figures)) !== 1) {
            throw new InvalidArgumentException(sprintf('A rate limit decision of policy "%s" carries the rule, the limit, the window and the count together, or none of them.', $policy));
        }
        if ($storeFailed && $rule !== null) {
            throw new InvalidArgumentException(sprintf('A rate limit decision of policy "%s" whose store failed carries no figures.', $policy));
        }
        if (($limit !== null && $limit < 0) || ($windowSeconds !== null && $windowSeconds < 1) || ($current !== null && $current < 0)) {
            throw new InvalidArgumentException(sprintf('A rate limit decision of policy "%s" has a limit below 0, a window below 1 second or a count below 0.', $policy));
        }
        if ($retryAfterSeconds !== null && ($allowed || $rule === null || $retryAfterSeconds < 1 || $retryAfterSeconds > (int) $windowSeconds || $limit === 0)) {
            throw new InvalidArgumentException(sprintf('A rate limit decision of policy "%s" has a retry delay only on a denial by a rule that is not a ban, between 1 second and its window.', $policy));
        }
        foreach ($inactiveRules as $inactive) {
            if (!is_string($inactive)) {
                throw new InvalidArgumentException(sprintf('A rate limit decision of policy "%s" names its rules switched off by strings, %s given.', $policy, get_debug_type($inactive)));
            }
        }
        $this->inactiveRules = array_values($inactiveRules);
        $this->remaining = $limit === null ? null : max(0, $limit - (int) $current);
    }

    /** Whether the operation goes on. */
    public function isAllowed(): bool
    {
        return $this->allowed;
    }

    /** Whether the operation is refused. */
    public function isDenied(): bool
    {
        return !$this->allowed;
    }

    /** Whether the operation is refused by a ban (a rule of limit 0). */
    public function isBan(): bool
    {
        return !$this->allowed && $this->limit === 0;
    }
}
