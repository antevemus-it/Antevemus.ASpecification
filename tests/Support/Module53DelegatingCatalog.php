<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Tests\Support;

use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleDefinition;
use Antevemus\ASpecification\Engine\DocumentMatrixState;
use Antevemus\ASpecification\Engine\InMemoryRuleCatalog;

/**
 * Module53DelegatingCatalog - A rule catalog over an InMemoryRuleCatalog that counts its reads, and whose capabilities
 * are chosen by the subclass (Module 53, forward 068, D3).
 *
 * It implements IRuleCatalog only, and carries the methods of IRuleTypeCatalog, IRuleStateCatalog and
 * IDocumentMatrixStateCatalog as plain public methods: an anonymous subclass that declares `implements` of any of them
 * is a catalog with exactly that combination of capabilities (the six combinations CachedRuleCatalog::decorate() tells
 * apart), without writing the delegation six times.
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Tests\Support
 */
abstract class Module53DelegatingCatalog implements IRuleCatalog
{
    /** @var array<string, int> Reads by method */
    public array $reads = [];

    public function __construct(protected readonly InMemoryRuleCatalog $inner)
    {
    }

    public function findRules(string $scope, ?string $scenario = null, array $filters = []): array
    {
        $this->count(__FUNCTION__);

        return $this->inner->findRules($scope, $scenario, $filters);
    }

    public function findDocumentRules(string $scope, ?string $scenario = null): array
    {
        $this->count(__FUNCTION__);

        return $this->inner->findDocumentRules($scope, $scenario);
    }

    public function findRuleByCode(string $code): ?IRuleDefinition
    {
        $this->count(__FUNCTION__);

        return $this->inner->findRuleByCode($code);
    }

    /** IRuleTypeCatalog, when the subclass declares it. */
    public function findRulesByType(string $scope, string $ruleType, array $filters = []): array
    {
        $this->count(__FUNCTION__);

        return $this->inner->findRulesByType($scope, $ruleType, $filters);
    }

    /** IRuleStateCatalog, when the subclass declares it. */
    public function findRulesByTypeWithInactive(string $scope, string $ruleType, array $filters = []): array
    {
        $this->count(__FUNCTION__);

        return $this->inner->findRulesByTypeWithInactive($scope, $ruleType, $filters);
    }

    /** IDocumentMatrixStateCatalog, when the subclass declares it. */
    public function findDocumentMatrixState(string $scope, ?string $scenario = null): DocumentMatrixState
    {
        $this->count(__FUNCTION__);

        return $this->inner->findDocumentMatrixState($scope, $scenario);
    }

    private function count(string $method): void
    {
        $this->reads[$method] = ($this->reads[$method] ?? 0) + 1;
    }
}
