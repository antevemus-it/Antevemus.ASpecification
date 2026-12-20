<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Helpers;

/**
 * ObjectHash - the text spl_object_hash() gives an object, built without calling it.
 *
 * PHP 8.6 deprecated spl_object_hash() in favour of spl_object_id(). Since PHP 8.1 (the floor of the
 * library is 8.2) that hash is the id of the object in 16 hexadecimal digits followed by 16 zeros, so this
 * class builds the same 32 characters from spl_object_id(): the keys, partition ids and hashCode() the
 * library derives from an object keep exactly the text they had. Like the hash, the text is unique among
 * the live objects and may be given again once an object is freed. It is not the plain spl_object_id():
 * its decimal text would take the key of a scalar identifier with the same number.
 *
 * @internal Not part of the public API; it may change without notice.
 *
 * @version    2.21.0
 * @package    Antevemus\ASpecification
 * @subpackage Helpers
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class ObjectHash
{
    private function __construct()
    {
    }

    /**
     * The 32 hexadecimal characters spl_object_hash() returns for the object since PHP 8.1.
     *
     * @param object $object Any object
     * @return string
     */
    public static function of(object $object): string
    {
        return sprintf('%016x%016x', spl_object_id($object), 0);
    }
}
