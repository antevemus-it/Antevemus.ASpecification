<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractEntity;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Column;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Id;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\IdStrategy;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Table;

/**
 * Account that is not audited (forward 070): the baseline of the statement count, and the entity
 * of onChange() without #[Audited].
 *
 * @version 2.20.0
 */
#[Table('aspec_plain_account')]
class PlainAccount extends AbstractEntity
{
    #[Id(strategy: IdStrategy::Assigned)]
    #[Column('id')]
    public int $id;

    #[Column('name')]
    public string $name;

    #[Column('balance')]
    public int $balance;

    public function __construct(int $id, string $name, int $balance = 0)
    {
        parent::__construct();
        $this->id = $id;
        $this->name = $name;
        $this->balance = $balance;
    }

    public function getEntityId(): int
    {
        return $this->id;
    }
}
