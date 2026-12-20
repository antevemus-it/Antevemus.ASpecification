<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractEntity;

/**
 * Entity whose identifier the test chooses (an object or a scalar), with one public tag, used by
 * PhpRuntimeDeprecationsTest to drive the keys the library gives to object identifiers
 * (BUG-20261219-F3HC).
 */
final class ObjectIdEntity extends AbstractEntity
{
    public function __construct(public readonly mixed $id, public string $tag = 'a')
    {
        parent::__construct();
    }

    public function getEntityId(): mixed
    {
        return $this->id;
    }
}
