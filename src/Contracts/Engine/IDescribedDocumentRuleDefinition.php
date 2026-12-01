<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Contracts\Engine;

/**
 * IDescribedDocumentRuleDefinition - A Document Requirement That Knows the Label of Its Group
 *
 * The description of the requirement group (2.17.0, forward 066, D5): the text an application shows for a
 * missing document ("Proof of income of the tenant"), kept in the `description` column of
 * `document_requirement_group` (the optional migration 2.17.0 of the header of the reference DDL). Without it an
 * application read the group table by hand to label a pending document.
 *
 * A separate interface, so that IDocumentRuleDefinition does not change and a class implementing it directly keeps
 * working untouched (the mold of IVersionedRuleDefinition, 2.13.0). DocumentRuleDefinition implements it; the
 * description is null when the catalog does not read the column (PdoRuleCatalog without `COLUMNS_SINCE_2_17`, or a
 * requirement built in code without one).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Contracts\Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
interface IDescribedDocumentRuleDefinition extends IDocumentRuleDefinition
{
    /**
     * The description of the requirement group, or null when there is none (not read; an empty column is read as null).
     *
     * @return string|null
     */
    public function getGroupDescription(): ?string;
}
