<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * ChangeOperation - What a Write Did to a Row
 *
 * Insert: the row did not exist and now does. Delete: the row was deleted, or a live row was marked
 * by a soft removal. Update: the row existed before and after with at least one column changed
 * (a restored soft-removed row included). Since 2.20.0 (forward 070, D3).
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
enum ChangeOperation: string
{
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
}
