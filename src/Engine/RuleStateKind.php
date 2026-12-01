<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

/**
 * RuleStateKind - Whether a Rule of a Type Applies, Was Switched Off, or Is Missing
 *
 * The kind of a RuleState (2.17.0, forward 066, D2), decided by RulePrecedence::findRuleState():
 * - Active: an active rule applies (RulePrecedence::findRule() answers it);
 * - Inactive: no active rule applies, and a rule that would apply was switched off: a choice of whoever configures
 *   the catalog, the check it carries is off;
 * - Missing: no rule applies and none was switched off, or an active rule exists only out of its validity window:
 *   a configuration gap, not a choice.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
enum RuleStateKind: string
{
    case Active = 'active';
    case Inactive = 'inactive';
    case Missing = 'missing';
}
