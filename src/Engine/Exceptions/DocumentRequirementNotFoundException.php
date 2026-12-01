<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine\Exceptions;

/**
 * DocumentRequirementNotFoundException - The Group or the Requirement to Change Is Not in the Document Matrix
 *
 * Thrown by DocumentRequirementEditor (2.17.0, forward 067, D3) when the group table has no row with the code, or
 * the requirement table no row with the natural key under a group of that code, active or not. The audited path never
 * creates nor deletes a row of the matrix: they come by a migration of the application, and adopt() records them.
 * getRuleCode() is the key of the entity in the history (the code of the group, or the canonical key of the
 * requirement).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class DocumentRequirementNotFoundException extends RuleCatalogEditorException
{
}
