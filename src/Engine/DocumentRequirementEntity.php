<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

/**
 * DocumentRequirementEntity - Which Table of the Document Matrix a Revision Is Of
 *
 * The `entity_kind` column of `document_requirement_change` (2.17.0, forward 067, D6):
 * - Group: a row of `document_requirement_group`, identified by its code
 * - Requirement: a row of `document_requirement`, identified by its natural key (DocumentRequirementKey: the code of
 *   its group, the document type and the alternative set), never by its numeric id, which a reload of the matrix by
 *   script does not keep
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
enum DocumentRequirementEntity: string
{
    case Group = 'group';
    case Requirement = 'requirement';
}
