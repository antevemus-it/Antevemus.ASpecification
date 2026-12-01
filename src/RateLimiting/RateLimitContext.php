<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Antevemus\ASpecification\RateLimiting\Exceptions\RateLimitConfigurationException;
use InvalidArgumentException;

/**
 * RateLimitContext - The Values of the Partitions of One Call
 *
 * The caller fills it (2.19.0, forward 069, D2): an HTTP adapter puts the address of the visitor, a use case the login
 * or the phone it works on, `['ip' => ..., 'login' => ...]`. A rule whose partition is not in the context is a
 * configuration error (RateLimitConfigurationException from the RateLimiter), never a rule skipped in silence.
 *
 * The values are kept private and never shown: __debugInfo() (var_dump(), print_r()) lists the names of the
 * partitions only, and no message of the namespace quotes a value. A value is a non-empty string, or an int (kept as
 * its decimal text); an empty value is refused, since it would put every caller without one in the same counter.
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class RateLimitContext
{
    /** @var array<string, string> Value by partition */
    private array $values;

    /**
     * @param array<string, string|int> $values Value by partition name
     * @throws InvalidArgumentException When a partition name is blank or a value is empty or not a string nor an int
     */
    public function __construct(array $values = [])
    {
        $clean = [];
        foreach ($values as $partition => $value) {
            $partition = (string) $partition;
            RateLimitRule::checkName('name of a partition of a rate limit context', $partition);
            $clean[$partition] = self::valueOf($partition, $value);
        }
        $this->values = $clean;
    }

    /**
     * A copy with the value of $partition set (replaced when present).
     *
     * @throws InvalidArgumentException As the constructor
     */
    public function with(string $partition, string|int $value): self
    {
        return new self([$partition => $value] + $this->values);
    }

    /** Whether the context carries a value for $partition. */
    public function has(string $partition): bool
    {
        return isset($this->values[$partition]);
    }

    /**
     * The value of $partition.
     *
     * @throws RateLimitConfigurationException When the context does not carry it
     */
    public function value(string $partition): string
    {
        if (!isset($this->values[$partition])) {
            throw new RateLimitConfigurationException(sprintf(
                'The rate limit context carries no value for partition "%s" (it carries: %s).',
                $partition,
                $this->values === [] ? 'none' : implode(', ', $this->partitions())
            ));
        }

        return $this->values[$partition];
    }

    /**
     * The names of the partitions the context carries, in byte order.
     *
     * @return list<string>
     */
    public function partitions(): array
    {
        $names = array_map('strval', array_keys($this->values));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * What var_dump() and print_r() show: the names of the partitions, never their values.
     *
     * @return array{partitions: list<string>}
     */
    public function __debugInfo(): array
    {
        return ['partitions' => $this->partitions()];
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function valueOf(string $partition, mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        if (!is_string($value)) {
            throw new InvalidArgumentException(sprintf('The value of partition "%s" of a rate limit context must be a string or an int, %s given.', $partition, get_debug_type($value)));
        }
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('The value of partition "%s" of a rate limit context is empty.', $partition));
        }

        return $value;
    }
}
