<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

/**
 * IRateLimitKeyHasher - The Key of a Counter, Without the Value in Clear
 *
 * The RateLimiter asks it for the key of each counter it reads or writes (2.19.0, forward 069, D3): one key per policy,
 * rule, partition and value of that partition. The value of a partition (an address, a login, a phone number) must
 * never reach the store in clear, nor be recoverable from the key without a secret: HmacRateLimitKeyHasher is the
 * implementation of the library. A key has at most IRateLimitStore::MAX_KEY_LENGTH printable ASCII characters (a fixed
 * length is best, so that it fits an index in every database) and is the same for the same four arguments, in every
 * process and every node that shares the store.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IRateLimitKeyHasher
{
    /**
     * The key of the counter of a value of a partition, under a rule of a policy.
     *
     * @param string $policy Name of the policy
     * @param string $rule Name of the rule
     * @param string $partition Name of the partition
     * @param string $value The value of the partition (never stored, logged or quoted)
     * @return string The key: at most IRateLimitStore::MAX_KEY_LENGTH printable ASCII characters
     */
    public function key(string $policy, string $rule, string $partition, string $value): string;
}
