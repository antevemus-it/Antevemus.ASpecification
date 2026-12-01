<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Engine;

use InvalidArgumentException;
use JsonException;

/**
 * DocumentRequirementKey - The Natural Key of a Requirement of the Document Matrix
 *
 * The identity of a row of `document_requirement` in the audited path (2.17.0, forward 067, D2): the code of its
 * group, the code of the document type and the alternative set (null when it has none), the unique key of the
 * reference DDL with the code of the group in place of `group_id`. The numeric id is the application's and is not
 * the identity in the history: a reload of the matrix by script does not keep it.
 *
 * The canonical text (toString(), the `entity_key` of the history) is the JSON array of the three values, in that
 * order, with null written: `["rent_docs","RG",null]`, `["rent_docs","CPF","identity"]`; JSON_UNESCAPED_UNICODE and
 * JSON_UNESCAPED_SLASHES, nothing else. It tells null from an empty set code, and a code with any character from
 * another. The form is a contract, like the photo (DocumentRequirementSnapshot): changing it is a MAJOR change.
 * fromString() reads only that form (the text must be the canonical text of the key it describes).
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Engine
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class DocumentRequirementKey
{
    /** Longest canonical text the history keeps (`entity_key VARCHAR(400)`). */
    public const MAX_LENGTH = 400;

    /** Flags of json_encode() for the canonical text. */
    public const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    /**
     * @param string $groupCode Code of the group (`document_requirement_group.code`)
     * @param string $documentTypeCode Code of the document type
     * @param string|null $alternativeSetCode Code of the alternative set (null = none)
     */
    public function __construct(
        public string $groupCode,
        public string $documentTypeCode,
        public ?string $alternativeSetCode = null
    ) {
    }

    /**
     * The key of a canonical requirement row (DocumentRequirementSnapshot::fromStoredRequirement()).
     *
     * @param array<string, mixed> $row
     */
    public static function ofRow(array $row): self
    {
        $set = $row['alternative_set_code'] ?? null;

        return new self((string) ($row['group_code'] ?? ''), (string) ($row['document_type_code'] ?? ''), $set === null ? null : (string) $set);
    }

    /**
     * The key of a canonical text (the inverse of toString()).
     *
     * @throws InvalidArgumentException When the text is not the canonical text of a key
     */
    public static function fromString(string $text): self
    {
        $invalid = new InvalidArgumentException('The text is not the canonical key of a document requirement (a JSON array of the group code, the document type code and the alternative set code or null).');
        try {
            $values = json_decode($text, true, 2, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw $invalid;
        }
        if (!is_array($values) || !array_is_list($values) || count($values) !== 3
            || !is_string($values[0]) || !is_string($values[1]) || ($values[2] !== null && !is_string($values[2]))) {
            throw $invalid;
        }
        $key = new self($values[0], $values[1], $values[2]);
        if ($key->toString() !== $text) {
            throw $invalid;
        }

        return $key;
    }

    /**
     * The canonical text: `["<group>","<document type>",<set or null>]`.
     *
     * @throws InvalidArgumentException When a code is not valid UTF-8
     */
    public function toString(): string
    {
        try {
            return json_encode([$this->groupCode, $this->documentTypeCode, $this->alternativeSetCode], self::JSON_FLAGS | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('A code of the key of a document requirement is not valid UTF-8.');
        }
    }

    /** True when both keys name the same requirement. */
    public function equals(self $other): bool
    {
        return $this->groupCode === $other->groupCode
            && $this->documentTypeCode === $other->documentTypeCode
            && $this->alternativeSetCode === $other->alternativeSetCode;
    }

    /**
     * A readable name for messages: `Document requirement "RG" of group "rent_docs"`, with the alternative set when
     * there is one. Codes only, never a value of a column.
     */
    public function label(): string
    {
        return sprintf(
            'Document requirement "%s" of group "%s"%s',
            $this->documentTypeCode,
            $this->groupCode,
            $this->alternativeSetCode === null ? '' : sprintf(' (alternative set "%s")', $this->alternativeSetCode)
        );
    }
}
