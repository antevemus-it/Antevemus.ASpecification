<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

use InvalidArgumentException;

/**
 * SensitiveNamePolicy - Secrets Recognized by the Name of the Column or Property
 *
 * Since 2.20.0 (forward 070, D11), on by default in PdoRepository: the name (column and property) is cut
 * into words at underscores, hyphens, dots, digits and camelCase humps, lower-cased; it is sensitive when
 * one word is in WORDS (password, senha, secret, token...) or two adjacent words form one of COMPOUNDS
 * (api key, private key...). "password_hash", "passwordHash", "senhaAcesso", "api-key", "reset_token" are
 * sensitive; "content_hash", "passenger", "pinned" are not. Values are never inspected.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class SensitiveNamePolicy implements ISensitiveDataPolicy
{
    /** Words that make a name sensitive on their own (English and Portuguese). */
    public const WORDS = [
        'password', 'passwd', 'pwd', 'passphrase', 'senha', 'senhas',
        'secret', 'secrets', 'secreta', 'secreto', 'segredo',
        'token', 'tokens', 'salt', 'pin', 'otp', 'totp', 'cvv', 'cvc',
        'credential', 'credentials', 'credencial', 'credenciais',
    ];

    /** Two adjacent words that make a name sensitive together. */
    public const COMPOUNDS = [
        'api key', 'private key', 'secret key', 'access key', 'signing key', 'encryption key',
        'chave api', 'chave privada', 'chave secreta', 'chave acesso',
    ];

    /** @var array<string, true> */
    private array $words;

    /** @var array<string, true> */
    private array $compounds;

    /**
     * @param list<string> $additionalWords More words, in lower case (letters only)
     * @throws InvalidArgumentException When a word is not lower-case letters
     */
    public function __construct(array $additionalWords = [])
    {
        foreach ($additionalWords as $word) {
            if (!is_string($word) || preg_match('/^[a-z]+$/', $word) !== 1) {
                throw new InvalidArgumentException(sprintf('A sensitive word must be lower-case letters; got "%s".', is_string($word) ? $word : get_debug_type($word)));
            }
        }
        $this->words = array_fill_keys([...self::WORDS, ...$additionalWords], true);
        $this->compounds = array_fill_keys(self::COMPOUNDS, true);
    }

    public function isSensitiveColumn(string $entityClass, string $column, string $property): bool
    {
        return $this->isSensitiveName($column) || $this->isSensitiveName($property);
    }

    public function isSensitiveValue(mixed $value): bool
    {
        return false;
    }

    /** True when the name, cut into words, holds a sensitive word or compound. */
    public function isSensitiveName(string $name): bool
    {
        $words = self::words($name);
        foreach ($words as $i => $word) {
            if (isset($this->words[$word]) || (isset($words[$i + 1]) && isset($this->compounds[$word . ' ' . $words[$i + 1]]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $spaced = (string) preg_replace(['/([a-z])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/'], '$1 $2', $name);

        return preg_split('/[^a-z]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
