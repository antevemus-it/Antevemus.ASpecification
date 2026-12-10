<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing\Exceptions;

use LogicException;

/**
 * AuditTrailMissingException - An Audited Entity Written Without a Trail
 *
 * Since 2.20.0 (forward 070, D8): thrown by PdoRepository before touching the database when an
 * entity mapped with #[Audited] is written and no trail was given to withAuditTrail().
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class AuditTrailMissingException extends LogicException
{
    /**
     * @param class-string $entityClass
     */
    public function __construct(public readonly string $entityClass)
    {
        parent::__construct(sprintf('%s is #[Audited]: give the repository a trail with withAuditTrail() before writing it.', $entityClass));
    }
}
