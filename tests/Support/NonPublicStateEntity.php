<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractUUIDEntity;

/**
 * Entity whose whole state is non-public, used by PhpRuntimeDeprecationsTest (BUG-20261216-NAJ5).
 *
 * The serializer has to read and write a private property, a protected one, a private array and the
 * protected readonly id inherited from AbstractUUIDEntity, all through reflection.
 */
class NonPublicStateEntity extends AbstractUUIDEntity
{
    /**
     * @param array<string, int> $counters
     */
    public function __construct(
        private string $secret = 'secret',
        protected int $level = 1,
        private array $counters = [],
    ) {
        parent::__construct();
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    /**
     * @return array<string, int>
     */
    public function getCounters(): array
    {
        return $this->counters;
    }
}
