<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

use JsonSerializable;

/**
 * RedactedValue - The Place of a Value the Trail Must Not Keep
 *
 * Since 2.20.0 (forward 070, D11): a change record carries this marker instead of the values of a
 * sensitive column, so the trail tells that the column changed (who, when, which operation) and never
 * what it held. One instance; compare with ChangeRecord::isRedacted() or "instanceof". PdoAuditTrail
 * stores it as {"$redacted": true}; json_encode() of a record gives the same.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class RedactedValue implements JsonSerializable
{
    private static ?self $instance = null;

    private function __construct()
    {
    }

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /** @return array{'$redacted': true} */
    public function jsonSerialize(): array
    {
        return ['$redacted' => true];
    }

    public function __toString(): string
    {
        return '[redacted]';
    }
}
