<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

/**
 * RuleRestriction - The Applicability Level of a Rule
 *
 * What RulePrecedence::restrictionOf() reads from a rule (2.17.0, forward 066, D4), the second criterion of the
 * precedence (a plan restriction over a product restriction over none):
 * - Plan: the rule carries a `plan_code` (not null, not empty);
 * - Product: no plan, a `product_code`;
 * - None: neither.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
enum RuleRestriction: string
{
    case Plan = 'plan';
    case Product = 'product';
    case None = 'none';
}
