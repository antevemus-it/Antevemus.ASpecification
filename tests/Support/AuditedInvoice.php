<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Entities\AbstractEntity;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Audited;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Column;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Id;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\IdStrategy;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\OneToMany;
use Antevemus\ASpecification\Repositories\Pdo\Mapping\Table;

/**
 * Audited invoice with a cascaded collection of audited lines (forward 070): the cascade writes the
 * lines through their own repository, which records them to its own trail.
 *
 * @version 2.20.0
 */
#[Table('aspec_audited_invoice')]
#[Audited]
class AuditedInvoice extends AbstractEntity
{
    #[Id(strategy: IdStrategy::Auto)]
    private ?int $id = null;

    /** @var list<AuditedInvoiceLine> */
    #[OneToMany(AuditedInvoiceLine::class, mappedBy: 'invoiceId', cascade: true)] public array $lines = [];

    public function __construct(#[Column] public string $number)
    {
        parent::__construct();
    }

    public function getEntityId(): ?int
    {
        return $this->id;
    }
}
