<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * ISensitiveDataPolicy - What a Change Record Must Never Carry
 *
 * Since 2.20.0 (forward 070, D11): decides which columns of a change record are recorded as changed
 * without their values (RedactedValue in their place). A column is hidden when a policy recognizes it by
 * its name (decided once per column) or recognizes one of its values (a document number written in a
 * column named "notes"). PdoRepository applies SensitiveNamePolicy by default and the policies given to
 * withSensitiveData(); a satellite adds the documents of its country without the core knowing them.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface ISensitiveDataPolicy
{
    /**
     * True when every value of the column is sensitive.
     *
     * @param class-string $entityClass
     * @param string $property The mapped property ('' for a column without one, as an unmapped soft delete mark)
     */
    public function isSensitiveColumn(string $entityClass, string $column, string $property): bool;

    /** True when this value is sensitive, whatever its column (never called with null). */
    public function isSensitiveValue(mixed $value): bool;
}
