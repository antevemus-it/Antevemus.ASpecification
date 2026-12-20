<?php

declare(strict_types=1);

/**
 * is.php - The DSL function is(), declared only below PHP 8.6
 *
 * PHP 8.6 deprecated functions named is(), and the notice comes when the declaration is compiled, so
 * functions.php requires this file only when PHP_VERSION_ID < 80600 (a file required inside an if is
 * compiled only when the require runs). From PHP 8.6 on, DSL\is() does not exist: use equalTo(), or
 * Spec::is() for a specification. Deprecated in 2.21.0, removed in 3.0.0.
 *
 * @package    Antevemus\ASpecification
 * @subpackage DSL
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */

namespace Antevemus\ASpecification\DSL;

use Antevemus\ASpecification\Contracts\ISpecification;
use Antevemus\ASpecification\Spec;

/**
 * Creates an identity/strict equality specification for the given value.
 *
 * @deprecated 2.21.0 Use equalTo() (Spec::is() for a specification). PHP 8.6 deprecated functions named
 *             is(), so this one is declared only below PHP 8.6; it is removed in 3.0.0.
 *
 * @param mixed $value Expected value
 * @return ISpecification Leaf equality specification
 */
function is(mixed $value): ISpecification
{
    return Spec::is($value);
}
