<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine\Exceptions;

use Antevemus\ASpecification\Engine\DocumentRequirementChangeCandidate;
use Antevemus\ASpecification\Results\SpecificationResult;
use Throwable;

/**
 * DocumentRequirementChangeRefusedException - The Change Guard Refused a Change of the Document Matrix
 *
 * Thrown by DocumentRequirementEditor (2.17.0, forward 067, D7), as RuleChangeRefusedException for a rule, when the
 * specification given to withChangeGuard() is not satisfied by the DocumentRequirementChangeCandidate, or cannot be
 * evaluated (the exception of the evaluation is the previous one). Nothing is written: no row, no history, no
 * baseline. getResult() carries the codes and messages of the guard, for the screen; the message of the exception
 * lists the codes only. getRuleCode() is the key of the entity in the history.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine\Exceptions
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class DocumentRequirementChangeRefusedException extends RuleCatalogEditorException
{
    /**
     * @param DocumentRequirementChangeCandidate $candidate The change the guard evaluated
     * @param SpecificationResult $result The evaluation of the guard
     * @param string $message Human-readable message
     * @param Throwable|null $previous The exception of the evaluation, when it could not be carried out
     */
    public function __construct(
        private readonly DocumentRequirementChangeCandidate $candidate,
        private readonly SpecificationResult $result,
        string $message,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $candidate->entityKey, $previous);
    }

    /** The change the guard evaluated. */
    public function getCandidate(): DocumentRequirementChangeCandidate
    {
        return $this->candidate;
    }

    /** The evaluation of the guard: its codes and messages. */
    public function getResult(): SpecificationResult
    {
        return $this->result;
    }
}
