<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * IAuditActorProvider - Who Writes, and in Which Context
 *
 * Since 2.20.0 (forward 070, D7). The library knows no session nor tenant: the application answers,
 * once per write, who is writing (a login, a job name; null when unknown) and the context worth keeping
 * (tenant, request identifier, ...).
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IAuditActorProvider
{
    /** Who is writing, or null when unknown. */
    public function actor(): ?string;

    /**
     * The context of the write.
     *
     * @return array<string, string>
     */
    public function context(): array;
}
