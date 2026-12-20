<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Specifications\AndSpecification;

/**
 * A malformed composite whose getSpecifications() lists itself, used by SpecificationTreeDumpTest to prove
 * that the dump marks a cycle instead of walking it again (BUG-20261218-TQK3).
 */
final class SelfListingSpecification extends AndSpecification
{
    public function getSpecifications(): array
    {
        return [$this];
    }
}
