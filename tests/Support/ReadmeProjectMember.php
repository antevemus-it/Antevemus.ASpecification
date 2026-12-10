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
 * The `ProjectMember` class of example 17.5 (docs/<language>/repositories/pdo-audit.md), as written
 * (renamed so that it cannot collide with an application class). Used by Module 55.
 *
 * @version 2.20.0
 */
#[Table('project_member')]
#[Audited]
class ReadmeProjectMember extends AbstractEntity
{
    #[Id(strategy: IdStrategy::Auto)]
    private ?int $id = null;

    public function __construct(
        #[Column('project_id')] public int $projectId,
        #[Column('user_id')] public int $userId,
        #[Column] public string $role,
    ) {
        parent::__construct();
    }

    public function getEntityId(): ?int
    {
        return $this->id;
    }
}
