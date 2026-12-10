<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractEntity;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Audited;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Column;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Id;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\IdStrategy;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Table;

/**
 * An audited entity with sensitive data (Module 55, D11): a password recognized by its name, a document
 * declared sensitive, and free notes where a document may be written.
 *
 * @version 2.20.0
 */
#[Table('aspec_audited_user')]
#[Audited(sensitive: ['document'])]
class AuditedUser extends AbstractEntity
{
    public function __construct(
        #[Id(strategy: IdStrategy::Assigned)] #[Column('id')] public int $id,
        #[Column('login')] public string $login,
        #[Column('password_hash')] public string $passwordHash,
        #[Column('document')] public ?string $document = null,
        #[Column('notes')] public ?string $notes = null,
    ) {
        parent::__construct();
    }

    public function getEntityId(): int
    {
        return $this->id;
    }
}
