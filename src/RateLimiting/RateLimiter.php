<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitConfigurationException;
use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitExceededException;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * RateLimiter - Checks, Counts and Resets the Rules of a Policy
 *
 * The verifier of the namespace (2.19.0, forward 069, D5). It limits an operation, wherever it comes from (a screen, an
 * API, a job, an MCP tool); limiting the HTTP request is the job of an adapter of the host, which calls it with the
 * address of the visitor in the context and answers 429 with `Retry-After`.
 *
 * - check() works in two phases, as the operation rate limiting of ABP does: it reads every rule first and refuses,
 *   counting nothing, when one is at its limit (a rule already exhausted never spends the quota of the others); then it
 *   counts each rule with IRateLimitStore::tryIncrement(), atomic within a rule. A rule that refuses in the second phase
 *   (another caller took its last operation in between) makes the decision a denial, and the rules counted before it
 *   stay counted: across rules the check is not atomic, within one rule it is.
 * - checkOrThrow() is check() that throws RateLimitExceededException on a denial.
 * - status() only reads: the decision check() would take, counting nothing.
 * - consume() only counts, without refusing (IRateLimitStore::increment()), and answers the status after counting: the
 *   login reads status() before checking the password and consume()s only a failure, so an attempt refused during the
 *   wait counts nothing and does not make the wait longer.
 * - reset() empties the counters of the policy for the values of the context (every window).
 *
 * The decision of a denial names the rule that refused: a ban first, otherwise the rule whose window turns last (the
 * longest `Retry-After`), ties to the first of the policy. Every rule of the policy needs its partition in the context
 * (RateLimitConfigurationException otherwise, before anything is read or written); the rules switched off of the policy
 * are only listed. When the store fails the failure goes to the reporter and the decision is the onStoreFailure of the
 * policy (`storeFailed` true); reset() reports the failure and throws it. One instant (the injectable clock, Unix
 * seconds as an int or a float; time() by default) serves every rule of a call.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RateLimiter
{
    private readonly Closure $clock;

    /**
     * @param IRateLimitStore $store The counters
     * @param IRateLimitKeyHasher $hasher The keys of the counters (HmacRateLimitKeyHasher)
     * @param IRateLimitErrorReporter $reporter Where a failure of the store goes
     * @param (Closure(): (int|float))|null $clock Current time in Unix seconds (default: time())
     */
    public function __construct(
        private readonly IRateLimitStore $store,
        private readonly IRateLimitKeyHasher $hasher,
        private readonly IRateLimitErrorReporter $reporter,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Checks the policy and, when every rule allows, counts the operation in each one.
     *
     * @throws RateLimitConfigurationException When a rule's partition is not in the context or the hasher answers an invalid key
     */
    public function check(RateLimitPolicy $policy, RateLimitContext $context): RateLimitDecision
    {
        $now = $this->now();
        $counters = $this->counters($policy, $context, $now);
        if ($counters === []) {
            return $this->unlimited($policy);
        }
        $refused = null;
        try {
            $counts = $this->read($counters);
            $blocking = self::blocking($counters, $counts);
            if ($blocking === null) {
                foreach ($counters as $i => $counter) {
                    $rule = $counter['rule'];
                    $after = $this->store->tryIncrement($counter['key'], $counter['start'], $rule->windowSeconds, $rule->limit);
                    if ($after === null) {
                        $refused = $i;
                        $counts[$i] = max($rule->limit, $this->store->count($counter['key'], $counter['start']));
                        break;
                    }
                    $counts[$i] = $after;
                }
            }
        } catch (Throwable $e) {
            return $this->storeFailure($policy, $e);
        }
        $denied = $blocking ?? $refused;
        if ($denied !== null) {
            return $this->denial($policy, $counters[$denied], $counts[$denied], $now);
        }

        return $this->allowance($policy, $counters, $counts);
    }

    /**
     * check(), throwing on a denial.
     *
     * @throws RateLimitExceededException When the decision is a denial (a rule, or a failed store under Deny)
     * @throws RateLimitConfigurationException As check()
     */
    public function checkOrThrow(RateLimitPolicy $policy, RateLimitContext $context): RateLimitDecision
    {
        $decision = $this->check($policy, $context);
        if (!$decision->allowed) {
            throw new RateLimitExceededException($decision);
        }

        return $decision;
    }

    /**
     * The decision check() would take now, counting nothing.
     *
     * @throws RateLimitConfigurationException As check()
     */
    public function status(RateLimitPolicy $policy, RateLimitContext $context): RateLimitDecision
    {
        $now = $this->now();
        $counters = $this->counters($policy, $context, $now);
        if ($counters === []) {
            return $this->unlimited($policy);
        }
        try {
            $counts = $this->read($counters);
        } catch (Throwable $e) {
            return $this->storeFailure($policy, $e);
        }

        return $this->verdict($policy, $counters, $counts, $now);
    }

    /**
     * Counts the operation in every rule, without refusing, and answers the status after counting.
     *
     * @throws RateLimitConfigurationException As check()
     */
    public function consume(RateLimitPolicy $policy, RateLimitContext $context): RateLimitDecision
    {
        $now = $this->now();
        $counters = $this->counters($policy, $context, $now);
        if ($counters === []) {
            return $this->unlimited($policy);
        }
        $counts = [];
        try {
            foreach ($counters as $i => $counter) {
                $counts[$i] = $this->store->increment($counter['key'], $counter['start'], $counter['rule']->windowSeconds);
            }
        } catch (Throwable $e) {
            return $this->storeFailure($policy, $e);
        }

        return $this->verdict($policy, $counters, $counts, $now);
    }

    /**
     * Empties the counters of every rule of the policy for the values of the context.
     *
     * @throws RateLimitConfigurationException As check()
     * @throws Throwable The failure of the store, after it was reported
     */
    public function reset(RateLimitPolicy $policy, RateLimitContext $context): void
    {
        $counters = $this->counters($policy, $context, $this->now());
        try {
            foreach ($counters as $counter) {
                $this->store->reset($counter['key']);
            }
        } catch (Throwable $e) {
            $this->report($policy, $e);
            throw $e;
        }
    }

    /**
     * The counter of each rule of the policy: the rule, its key, the start and the end of its window.
     *
     * @return list<array{rule: RateLimitRule, key: string, start: int, end: int}>
     * @throws RateLimitConfigurationException
     */
    private function counters(RateLimitPolicy $policy, RateLimitContext $context, int $now): array
    {
        $counters = [];
        foreach ($policy->rules as $rule) {
            if (!$context->has($rule->partition)) {
                throw new RateLimitConfigurationException(sprintf(
                    'Rule "%s" of rate limit policy "%s" partitions by "%s", which the context does not carry (it carries: %s).',
                    $rule->name,
                    $policy->name,
                    $rule->partition,
                    $context->partitions() === [] ? 'none' : implode(', ', $context->partitions())
                ));
            }
            $key = $this->hasher->key($policy->name, $rule->name, $rule->partition, $context->value($rule->partition));
            try {
                RateLimitStoreSupport::checkKey($key);
            } catch (InvalidArgumentException $e) {
                throw new RateLimitConfigurationException(sprintf('The key hasher answered an invalid key for rule "%s" of rate limit policy "%s": %s', $rule->name, $policy->name, $e->getMessage()));
            }
            $start = $rule->windowStart($now);
            $counters[] = ['rule' => $rule, 'key' => $key, 'start' => $start, 'end' => $start + $rule->windowSeconds];
        }

        return $counters;
    }

    /**
     * @param list<array{rule: RateLimitRule, key: string, start: int, end: int}> $counters
     * @return array<int, int>
     */
    private function read(array $counters): array
    {
        $counts = [];
        foreach ($counters as $i => $counter) {
            $counts[$i] = $this->store->count($counter['key'], $counter['start']);
        }

        return $counts;
    }

    /**
     * The decision of a status: a denial when a rule is at its limit, an allowance otherwise.
     *
     * @param list<array{rule: RateLimitRule, key: string, start: int, end: int}> $counters
     * @param array<int, int> $counts
     */
    private function verdict(RateLimitPolicy $policy, array $counters, array $counts, int $now): RateLimitDecision
    {
        $blocking = self::blocking($counters, $counts);

        return $blocking === null ? $this->allowance($policy, $counters, $counts) : $this->denial($policy, $counters[$blocking], $counts[$blocking], $now);
    }

    /**
     * The rule that refuses, among the ones at their limit: a ban first, otherwise the one whose window turns last,
     * ties to the first of the policy; null when none is at its limit.
     *
     * @param list<array{rule: RateLimitRule, key: string, start: int, end: int}> $counters
     * @param array<int, int> $counts
     */
    private static function blocking(array $counters, array $counts): ?int
    {
        $chosen = null;
        foreach ($counters as $i => $counter) {
            if ($counts[$i] < $counter['rule']->limit) {
                continue;
            }
            if ($chosen === null) {
                $chosen = $i;
                continue;
            }
            $best = $counters[$chosen];
            $ban = $counter['rule']->isBan();
            if (($ban && !$best['rule']->isBan()) || ($ban === $best['rule']->isBan() && $counter['end'] > $best['end'])) {
                $chosen = $i;
            }
        }

        return $chosen;
    }

    /**
     * @param array{rule: RateLimitRule, key: string, start: int, end: int} $counter
     */
    private function denial(RateLimitPolicy $policy, array $counter, int $current, int $now): RateLimitDecision
    {
        $rule = $counter['rule'];

        return new RateLimitDecision(
            false,
            $policy->name,
            $rule->name,
            $rule->limit,
            $rule->windowSeconds,
            $current,
            $rule->isBan() ? null : $counter['end'] - $now,
            $policy->inactiveRules
        );
    }

    /**
     * An allowance with the figures of the rule with the fewest operations left (ties: the first of the policy).
     *
     * @param list<array{rule: RateLimitRule, key: string, start: int, end: int}> $counters
     * @param array<int, int> $counts
     */
    private function allowance(RateLimitPolicy $policy, array $counters, array $counts): RateLimitDecision
    {
        $chosen = 0;
        foreach ($counters as $i => $counter) {
            if ($counter['rule']->limit - $counts[$i] < $counters[$chosen]['rule']->limit - $counts[$chosen]) {
                $chosen = $i;
            }
        }
        $rule = $counters[$chosen]['rule'];

        return new RateLimitDecision(true, $policy->name, $rule->name, $rule->limit, $rule->windowSeconds, $counts[$chosen], null, $policy->inactiveRules);
    }

    /** The decision of a policy whose rules are all switched off: allowed, without figures. */
    private function unlimited(RateLimitPolicy $policy): RateLimitDecision
    {
        return new RateLimitDecision(true, $policy->name, inactiveRules: $policy->inactiveRules);
    }

    /** Reports a failure of the store and answers the onStoreFailure of the policy. */
    private function storeFailure(RateLimitPolicy $policy, Throwable $error): RateLimitDecision
    {
        $this->report($policy, $error);

        return new RateLimitDecision($policy->onStoreFailure === RateLimitStoreFailure::Allow, $policy->name, inactiveRules: $policy->inactiveRules, storeFailed: true);
    }

    /** Hands a failure to the reporter; a failing reporter is ignored. */
    private function report(RateLimitPolicy $policy, Throwable $error): void
    {
        try {
            $this->reporter->report($policy->name, $error);
        } catch (Throwable) {
            // A broken reporter never changes a decision
        }
    }

    private function now(): int
    {
        return (int) floor((float) ($this->clock)());
    }
}
