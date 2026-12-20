<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractUUIDEntity;

/**
 * Entity with one public tag, used by PhpRuntimeDeprecationsTest to drive a partition graph
 * (BUG-20261218-CT7I).
 */
class TaggedProbeEntity extends AbstractUUIDEntity
{
    public function __construct(public string $tag = 'a')
    {
        parent::__construct();
    }
}
