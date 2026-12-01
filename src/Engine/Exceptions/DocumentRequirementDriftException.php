<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine\Exceptions;

use Antevemus\ASpecification\Engine\DocumentRequirementDrift;

/**
 * DocumentRequirementDriftException - The Row of the Document Matrix Was Changed Outside the Editor
 *
 * Thrown by DocumentRequirementEditor (2.17.0, forward 067, D7), as RuleCatalogDriftException for a rule, when a
 * change would build on a group or a requirement whose row is not the photo of its version in the history
 * (RuleDriftKind::Modified: an UPDATE by hand that kept or lowered the version; for a requirement, also a change of
 * the scope or the scenario of its group, which its photo carries). Writing on top of it would hide the change made
 * by hand: nothing is written. Raising the version of the row by hand (`UPDATE document_requirement SET version =
 * version + 1 WHERE ...`) records that change as a version of its own, whose baseline the next change through the
 * editor (or adopt()) writes. getRuleCode() is the key of the entity in the history.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class DocumentRequirementDriftException extends RuleCatalogEditorException
{
    /**
     * @param DocumentRequirementDrift $drift How the row departs from the history
     * @param string $message Human-readable message
     */
    public function __construct(private readonly DocumentRequirementDrift $drift, string $message)
    {
        parent::__construct($message, $drift->entityKey);
    }

    /** How the row departs from the history. */
    public function getDrift(): DocumentRequirementDrift
    {
        return $this->drift;
    }
}
