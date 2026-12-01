<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Contracts\Engine\IDocumentRequirementStore;
use Antevemus\ASpecification\Engine\DocumentRequirementEntity;
use Antevemus\ASpecification\Engine\DocumentRequirementKey;
use Antevemus\ASpecification\Engine\DocumentRequirementRevision;
use Antevemus\ASpecification\Engine\RuleChangeKind;
use Antevemus\ASpecification\Persistence\ITransactionManager;
use RuntimeException;

/**
 * A document matrix store that delegates everything and fails on the append of a history row that is not a baseline,
 * after the compare-and-set of the row and the baseline went through (forward 067): the transaction of the store must
 * roll every write back, in memory and over PDO. With vanishAfterNextChange(), the row is gone after its change.
 *
 * @version 2.17.0
 */
final class FailingDocumentRequirementStore implements IDocumentRequirementStore
{
    public bool $armed = true;

    private bool $vanish = false;

    private bool $changed = false;

    public function __construct(private readonly IDocumentRequirementStore $inner)
    {
    }

    /** From the next compare-and-set on, the row is gone (a store that loses what it wrote). */
    public function vanishAfterNextChange(): void
    {
        $this->vanish = true;
        $this->changed = false;
    }

    public function assertReady(): void
    {
        $this->inner->assertReady();
    }

    public function supportsGroupDescription(): bool
    {
        return $this->inner->supportsGroupDescription();
    }

    public function findGroup(string $code): ?array
    {
        return $this->vanish && $this->changed ? null : $this->inner->findGroup($code);
    }

    public function findGroups(): array
    {
        return $this->inner->findGroups();
    }

    public function findRequirement(DocumentRequirementKey $key): ?array
    {
        return $this->vanish && $this->changed ? null : $this->inner->findRequirement($key);
    }

    public function findRequirements(): array
    {
        return $this->inner->findRequirements();
    }

    public function compareAndSetGroup(string $code, int $expectedVersion, array $changes): bool
    {
        $this->changed = $this->inner->compareAndSetGroup($code, $expectedVersion, $changes);

        return $this->changed;
    }

    public function compareAndSetRequirement(DocumentRequirementKey $key, int $expectedVersion, array $changes): bool
    {
        $this->changed = $this->inner->compareAndSetRequirement($key, $expectedVersion, $changes);

        return $this->changed;
    }

    public function appendRevision(DocumentRequirementRevision $revision): bool
    {
        if ($this->armed && $revision->kind !== RuleChangeKind::Baseline) {
            throw new RuntimeException('injected failure after the row and the baseline were written');
        }

        return $this->inner->appendRevision($revision);
    }

    public function findRevision(DocumentRequirementEntity $entity, string $entityKey, int $version): ?DocumentRequirementRevision
    {
        return $this->inner->findRevision($entity, $entityKey, $version);
    }

    public function lastRevisions(DocumentRequirementEntity $entity, ?string $entityKey = null): array
    {
        return $this->inner->lastRevisions($entity, $entityKey);
    }

    public function history(?DocumentRequirementEntity $entity = null, ?string $entityKey = null, int $limit = 50): array
    {
        return $this->inner->history($entity, $entityKey, $limit);
    }

    public function getTransactionManager(): ITransactionManager
    {
        return $this->inner->getTransactionManager();
    }
}
