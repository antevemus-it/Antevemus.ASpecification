<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Closure;
use InvalidArgumentException;

/**
 * HmacRateLimitKeyHasher - Keys of 64 Hexadecimal Characters, the Value Under an HMAC
 *
 * The key hasher of the library (2.19.0, forward 069, D3):
 * - the value of the partition goes through its normalizer, when one was given for the partition (lower case for a
 *   login or an e-mail, digits and `+` for a phone), so that two spellings of one value share a counter;
 * - the normalized value goes through HMAC-SHA-256 under the secret, so it cannot be recovered from the store;
 * - the key is the SHA-256, in lower-case hexadecimal (64 characters, fixed), of the policy, the rule, the partition
 *   (each one prefixed by its length, so no two compositions collide) and that HMAC.
 *
 * The secret has at least MIN_SECRET_BYTES bytes, is never shown (__debugInfo() lists the partitions with a
 * normalizer only) and must be the same on every node that shares the store. Changing it starts every counter at
 * zero: the old keys are not found again, and the retention removes them once their windows end.
 *
 * <code>
 * $hasher = new HmacRateLimitKeyHasher($secret, ['login' => fn(string $v): string => mb_strtolower(trim($v))]);
 * </code>
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class HmacRateLimitKeyHasher implements IRateLimitKeyHasher
{
    /** Shortest secret accepted, in bytes. */
    public const MIN_SECRET_BYTES = 16;

    /** Length of every key, in characters. */
    public const KEY_LENGTH = 64;

    /** Version of the composition of a key: a new composition is a new version, never the same keys changed. */
    private const COMPOSITION = 'aspec.rate_limit.v1';

    /** @var array<string, Closure(string): string> Normalizer by partition */
    private readonly array $normalizers;

    /**
     * @param string $secret Secret of the HMAC (at least MIN_SECRET_BYTES bytes)
     * @param array<string, Closure(string): string> $normalizers Normalizer of the value, by partition name
     * @throws InvalidArgumentException When the secret is too short or a normalizer is not a Closure
     */
    public function __construct(#[\SensitiveParameter] private readonly string $secret, array $normalizers = [])
    {
        if (strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new InvalidArgumentException(sprintf('The secret of a rate limit key hasher must have at least %d bytes, %d given.', self::MIN_SECRET_BYTES, strlen($secret)));
        }
        foreach ($normalizers as $partition => $normalizer) {
            if (!$normalizer instanceof Closure) {
                throw new InvalidArgumentException(sprintf('The normalizer of partition "%s" must be a Closure, %s given.', (string) $partition, get_debug_type($normalizer)));
            }
        }
        $this->normalizers = $normalizers;
    }

    /**
     * {@inheritdoc}
     *
     * @throws InvalidArgumentException When the normalizer of the partition answers something else than a non-empty string
     */
    public function key(string $policy, string $rule, string $partition, string $value): string
    {
        if (isset($this->normalizers[$partition])) {
            $value = ($this->normalizers[$partition])($value);
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException(sprintf('The normalizer of partition "%s" must answer a non-empty string, %s given.', $partition, is_string($value) ? 'an empty string' : get_debug_type($value)));
            }
        }
        $composition = self::COMPOSITION;
        foreach ([$policy, $rule, $partition] as $part) {
            $composition .= "\n" . strlen($part) . ':' . $part;
        }

        return hash('sha256', $composition . "\n" . hash_hmac('sha256', $value, $this->secret));
    }

    /**
     * What var_dump() and print_r() show: the partitions with a normalizer, never the secret.
     *
     * @return array{normalizers: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['normalizers' => array_map('strval', array_keys($this->normalizers))];
    }
}
