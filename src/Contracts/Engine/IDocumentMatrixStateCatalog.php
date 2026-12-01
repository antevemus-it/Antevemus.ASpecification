<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Contracts\Engine;

use Antevemus\ASpecification\Engine\DocumentMatrixState;

/**
 * IDocumentMatrixStateCatalog - The Document Requirements of a Scope With What Was Switched Off (2.18.0, forward 068, D2)
 *
 * IRuleCatalog::findDocumentRules() reads the active groups and the active requirements only, so a scope and a scenario
 * without any group and a scope and a scenario whose groups were all switched off are the same empty list. An application
 * that tells the two apart (switched off is a choice of whoever configures the matrix: nothing is required; nothing
 * configured is a gap, to be reported) needs the rows the active read leaves out. findDocumentMatrixState() returns them
 * with the active read in one read, and decides the state (DocumentMatrixState: Active, Inactive or Missing).
 *
 * A capability apart, as IRuleTypeCatalog (2.5.0) and IRuleStateCatalog (2.17.0): IRuleCatalog gains no method, so a
 * class implementing it outside the library keeps working untouched, and findDocumentRules() keeps its SQL and its answer.
 * Implemented by InMemoryRuleCatalog and PdoRuleCatalog; CachedRuleCatalog::decorate() keeps it.
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Contracts\Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IDocumentMatrixStateCatalog
{
    /**
     * The state of the document requirement matrix for the scope and the scenario, with the scope and scenario matching of
     * IRuleCatalog::findDocumentRules() (exact scope; a group without scenario applies to every scenario; null or '' =
     * the groups without scenario only). The decision:
     *
     * 1. Active when `rules`, exactly what findDocumentRules() answers for the same arguments, is not empty;
     * 2. otherwise Inactive when a group that applies is switched off, or a requirement switched off belongs to a group
     *    that applies and is on (a choice: nothing is required);
     * 3. otherwise Missing (no group applies, or only groups that are on and have no requirement: a configuration gap).
     *
     * `inactiveGroups` lists the codes of the groups that apply and are switched off, and `inactiveRequirements` the keys
     * of the requirements switched off inside the groups that apply and are on, whatever the kind. A requirement of a group
     * switched off is not listed: the group is what was switched off.
     *
     * @param string $scope Operational scope
     * @param string|null $scenario Specific scenario; null = scope-global groups only
     * @return DocumentMatrixState
     */
    public function findDocumentMatrixState(string $scope, ?string $scenario = null): DocumentMatrixState;
}
