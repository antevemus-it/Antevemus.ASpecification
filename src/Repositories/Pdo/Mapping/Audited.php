<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Repositories\Pdo\Mapping;

use Attribute;

/**
 * Audited - Every Write of the Entity Leaves a Change Record
 *
 * `#[Audited]` on the class (since 2.20.0, forward 070): each INSERT, UPDATE and removal (hard or
 * soft) of the entity through PdoRepository records, inside the transaction of the write, one
 * Auditing\ChangeRecord with the operation and, column by column, the value before and after, to the
 * trail given to PdoRepository::withAuditTrail(). A write of an audited entity without a trail is
 * refused before touching the database. Set operations (updateWhere(), removeAllEntitiesSpecifiedBy(),
 * insertAll()) record one change per row.
 *
 * `exclude` lists the properties or columns that never reach the trail (a large content); `sensitive`
 * lists the ones whose change is recorded without its values (Auditing\RedactedValue in their place).
 * Besides them, a column whose name or value a sensitive data policy recognizes is recorded the same way
 * (Auditing\SensitiveNamePolicy, on by default: password, senha, secret, token and the like; a policy of
 * your own through PdoRepository::withSensitiveData()). The identifier can be neither. Inherited like #[Table]: the last one of the hierarchy wins.
 * The builder equivalent is EntityMapping::audited().
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Repositories\Pdo\Mapping
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Audited
{
    /**
     * @param list<string> $exclude Properties or columns left out of the change records
     * @param list<string> $sensitive Properties or columns recorded as changed, never with their values
     */
    public function __construct(
        public readonly array $exclude = [],
        public readonly array $sensitive = []
    ) {
    }
}
