<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractEntity;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Audited;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Column;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Id;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\IdStrategy;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\SoftDelete;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Table;

/**
 * Audited account of the change tracking tests (forward 070): an assigned identifier, a secret left
 * out of the trail by its property name (its column has another name), and a soft delete mark that
 * is not mapped to a property.
 *
 * @version 2.20.0
 */
#[Table('aspec_audited_account')]
#[SoftDelete('deleted_at')]
#[Audited(exclude: ['secret'])]
class AuditedAccount extends AbstractEntity
{
    #[Id(strategy: IdStrategy::Assigned)]
    #[Column('id')]
    public int $id;

    #[Column('name')]
    public string $name;

    #[Column('balance')]
    public int $balance;

    #[Column('secret_hash')]
    public ?string $secret;

    public function __construct(int $id, string $name, int $balance = 0, ?string $secret = null)
    {
        parent::__construct();
        $this->id = $id;
        $this->name = $name;
        $this->balance = $balance;
        $this->secret = $secret;
    }

    public function getEntityId(): int
    {
        return $this->id;
    }
}
