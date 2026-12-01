<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use Antevemus\ASpecification\Engine\Exceptions\RuleCatalogStoreException;
use JsonException;

/**
 * DocumentRequirementSnapshot - The Canonical Photo of a Row of the Document Matrix and Its Hash
 *
 * The form in which the history of the document matrix keeps a version of a group or of a requirement (2.17.0,
 * forward 067, D6), in the shape of RuleSnapshot (forward 060): a JSON object with every canonical column of the
 * row, `version` and `active` included, keys in alphabetical order, null written explicitly, and the hash
 * `sha256:<64 hex>` of that text (RuleSnapshot::hash()). The same row gives the same text and the same hash in every
 * database and in memory.
 *
 * - A group (GROUP_COLUMNS): `active`, `code`, `description`, `scenario`, `scope`, `sort_order`, `version`.
 *   `description` is always present: the description of the group as stored when the store keeps it
 *   (IDocumentRequirementStore::supportsGroupDescription(): in memory always; over PDO when the column map has
 *   `group_description`, the optional column of 2.17.0), null otherwise. The key is in the form whether the store
 *   keeps it or not, so mapping the column later does not change the form; but a group that already has a description
 *   then shows as changed outside the editor (findDrift(): modified) until its version is raised by hand and the
 *   baseline of that version written (adopt())
 * - A requirement (REQUIREMENT_COLUMNS): `active`, `alternative_set_code`, `condition_expression`,
 *   `document_type_code`, `group_code`, `requirement_mode`, `scenario`, `scope`, `sort_order`, `version`: its own
 *   columns, plus the code, the scope and the scenario of its group, so that a revision reads on its own (D6), with
 *   the keys of DocumentRuleDefinition::fromArray(). It does not carry `active` nor `sort_order` of the group:
 *   switching a group off does not change the photo of its requirements, and writes no revision of them; the effective
 *   state of a requirement is its own AND the one of its group
 * - texts as stored (`scenario` '' stays ''; a condition keeps its spaces); `requirement_mode` as its value (`all`,
 *   `any`, `one_of_set`), read as the catalog reads it (a NULL or blank value is `all`, case and surrounding spaces
 *   ignored) except that an unknown value is refused; `sort_order` (0 when NULL) and `version` as integers; `active`
 *   as a boolean ('Y'/'N', a CHAR(1) padded with spaces included)
 * - RuleSnapshot::JSON_FLAGS (JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)
 *
 * The form is a contract, like RuleSnapshot: a photo written by one release is read and checked by every other of
 * the 2.x line, so changing it is a MAJOR change. The stored values are read strictly: a value that cannot be read is
 * a RuleCatalogStoreException that names the group or the requirement and the column, never the value.
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class DocumentRequirementSnapshot
{
    /** The columns of the photo of a group, in the order of its keys (alphabetical). */
    public const GROUP_COLUMNS = ['active', 'code', 'description', 'scenario', 'scope', 'sort_order', 'version'];

    /** The columns of the photo of a requirement, in the order of its keys (alphabetical). */
    public const REQUIREMENT_COLUMNS = [
        'active', 'alternative_set_code', 'condition_expression', 'document_type_code', 'group_code',
        'requirement_mode', 'scenario', 'scope', 'sort_order', 'version',
    ];

    /**
     * The columns of the photo of an entity.
     *
     * @return list<string>
     */
    public static function columns(DocumentRequirementEntity $entity): array
    {
        return $entity === DocumentRequirementEntity::Group ? self::GROUP_COLUMNS : self::REQUIREMENT_COLUMNS;
    }

    /**
     * The canonical row of a stored group: every column of GROUP_COLUMNS, in that order.
     *
     * @param array<string, mixed> $stored Values by canonical column, as a store holds them (`active` as 'Y'/'N' or
     *                                     a boolean); a missing `description` is null
     * @return array<string, mixed>
     * @throws RuleCatalogStoreException When a value cannot be read
     */
    public static function fromStoredGroup(array $stored): array
    {
        $code = self::text($stored['code'] ?? null);
        if ($code === null || $code === '') {
            throw new RuleCatalogStoreException('A stored document requirement group has no code.');
        }
        $label = sprintf('Document requirement group "%s"', $code);

        return [
            'active' => self::storedActive($label, $code, $stored['active'] ?? null),
            'code' => $code,
            'description' => self::text($stored['description'] ?? null),
            'scenario' => self::text($stored['scenario'] ?? null),
            'scope' => self::requiredText($label, $code, 'scope', $stored['scope'] ?? null),
            'sort_order' => self::storedInteger($label, $code, 'sort_order', $stored['sort_order'] ?? 0),
            'version' => self::storedVersion($label, $code, $stored['version'] ?? null),
        ];
    }

    /**
     * The canonical row of a stored requirement: every column of REQUIREMENT_COLUMNS, in that order.
     *
     * @param array<string, mixed> $stored Values by canonical column (the code, scope and scenario of the group
     *                                     included), as a store holds them
     * @return array<string, mixed>
     * @throws RuleCatalogStoreException When a value cannot be read
     */
    public static function fromStoredRequirement(array $stored): array
    {
        $group = self::text($stored['group_code'] ?? null);
        $type = self::text($stored['document_type_code'] ?? null);
        if ($group === null || $group === '' || $type === null || $type === '') {
            throw new RuleCatalogStoreException('A stored document requirement has no group code or no document type code.');
        }
        $set = self::text($stored['alternative_set_code'] ?? null);
        $key = new DocumentRequirementKey($group, $type, $set);
        $label = $key->label();
        $entityKey = self::keyText($key);

        return [
            'active' => self::storedActive($label, $entityKey, $stored['active'] ?? null),
            'alternative_set_code' => $set,
            'condition_expression' => self::text($stored['condition_expression'] ?? null),
            'document_type_code' => $type,
            'group_code' => $group,
            'requirement_mode' => self::storedMode($label, $entityKey, $stored['requirement_mode'] ?? null),
            'scenario' => self::text($stored['scenario'] ?? null),
            'scope' => self::requiredText($label, $entityKey, 'scope', $stored['scope'] ?? null),
            'sort_order' => self::storedInteger($label, $entityKey, 'sort_order', $stored['sort_order'] ?? 0),
            'version' => self::storedVersion($label, $entityKey, $stored['version'] ?? null),
        ];
    }

    /**
     * The canonical row of a stored row of an entity.
     *
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     * @throws RuleCatalogStoreException When a value cannot be read
     */
    public static function fromStored(DocumentRequirementEntity $entity, array $stored): array
    {
        return $entity === DocumentRequirementEntity::Group ? self::fromStoredGroup($stored) : self::fromStoredRequirement($stored);
    }

    /**
     * The key of a canonical row in the history (`entity_key`): the code of a group, the canonical text of the key
     * of a requirement (DocumentRequirementKey::toString()).
     *
     * @param array<string, mixed> $row
     * @throws RuleCatalogStoreException When a code of the key cannot be encoded
     */
    public static function entityKey(DocumentRequirementEntity $entity, array $row): string
    {
        return $entity === DocumentRequirementEntity::Group
            ? (string) ($row['code'] ?? '')
            : self::keyText(DocumentRequirementKey::ofRow($row));
    }

    /**
     * The photo of a canonical row: the JSON text of the history.
     *
     * @param array<string, mixed> $row A canonical row (fromStored(), or a decoded photo)
     * @throws RuleCatalogStoreException When a column is missing or a value cannot be encoded
     */
    public static function encode(DocumentRequirementEntity $entity, array $row): string
    {
        $ordered = [];
        foreach (self::columns($entity) as $column) {
            if (!array_key_exists($column, $row)) {
                throw new RuleCatalogStoreException(sprintf('The photo of a document requirement %s needs the column %s.', $entity->value, $column));
            }
            $ordered[$column] = $row[$column];
        }
        try {
            return json_encode($ordered, RuleSnapshot::JSON_FLAGS | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuleCatalogStoreException(sprintf('The photo of a document requirement %s cannot be encoded as JSON (a text that is not UTF-8).', $entity->value), null, $e);
        }
    }

    /**
     * The canonical row of a photo (the inverse of encode()).
     *
     * @return array<string, mixed>
     * @throws RuleCatalogStoreException When the text is not the photo of a row of that entity
     */
    public static function decode(DocumentRequirementEntity $entity, string $snapshot): array
    {
        try {
            $row = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuleCatalogStoreException('A photo of the document matrix history is not valid JSON.', null, $e);
        }
        if (!is_array($row) || array_keys($row) !== self::columns($entity)) {
            throw new RuleCatalogStoreException(sprintf('A photo of the document matrix history does not have the columns of a %s, in order.', $entity->value));
        }

        return $row;
    }

    /**
     * The requirement of a canonical requirement row, as PdoRuleCatalog::findDocumentRules() reads it (active or
     * not).
     *
     * @param array<string, mixed> $row A canonical requirement row
     */
    public static function definition(array $row): DocumentRuleDefinition
    {
        unset($row['version']);

        return DocumentRuleDefinition::fromArray($row);
    }

    private static function keyText(DocumentRequirementKey $key): string
    {
        try {
            return $key->toString();
        } catch (\InvalidArgumentException $e) {
            throw new RuleCatalogStoreException('A stored document requirement has a code that is not valid UTF-8.', null, $e);
        }
    }

    private static function text(mixed $raw): ?string
    {
        if (is_resource($raw)) {
            $raw = stream_get_contents($raw);
        }

        return $raw === null ? null : (string) $raw;
    }

    private static function requiredText(string $label, string $key, string $column, mixed $raw): string
    {
        return self::text($raw) ?? throw self::unreadable($label, $key, $column, 'a text');
    }

    private static function storedActive(string $label, string $key, mixed $raw): bool
    {
        if (is_bool($raw)) {
            return $raw;
        }
        $text = is_string($raw) ? rtrim($raw, ' ') : null;
        if ($text === 'Y' || $text === 'N') {
            return $text === 'Y';
        }

        throw self::unreadable($label, $key, 'active', "'Y' or 'N'");
    }

    private static function storedInteger(string $label, string $key, string $column, mixed $raw): int
    {
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^-?\d+$/D', $raw) === 1) {
            return (int) $raw;
        }

        throw self::unreadable($label, $key, $column, 'an integer');
    }

    private static function storedVersion(string $label, string $key, mixed $raw): int
    {
        $version = $raw === null ? null : self::storedInteger($label, $key, 'version', $raw);
        if ($version === null || $version < 1) {
            throw self::unreadable($label, $key, 'version', 'an integer of at least 1');
        }

        return $version;
    }

    /**
     * The mode as the catalog reads it (DocumentRequirementMode::fromOrDefault(): a NULL or blank value is `all`,
     * case and surrounding spaces ignored), except that an unknown value is refused instead of read as `all`.
     */
    private static function storedMode(string $label, string $key, mixed $raw): string
    {
        if ($raw instanceof DocumentRequirementMode) {
            return $raw->value;
        }
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            return DocumentRequirementMode::ALL->value;
        }
        $mode = is_string($raw) ? DocumentRequirementMode::tryFrom(strtolower(trim($raw))) : null;
        if ($mode === null) {
            throw self::unreadable($label, $key, 'requirement_mode', 'all, any or one_of_set');
        }

        return $mode->value;
    }

    private static function unreadable(string $label, string $key, string $column, string $expected): RuleCatalogStoreException
    {
        return new RuleCatalogStoreException(sprintf('%s: column %s holds a value the editor cannot read (expected %s).', $label, $column, $expected), $key);
    }
}
