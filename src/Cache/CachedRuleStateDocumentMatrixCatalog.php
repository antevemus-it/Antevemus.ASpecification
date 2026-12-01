<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Cache;

use Antevemus\ASpecification\Contracts\Engine\IDocumentMatrixStateCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\Engine\DocumentMatrixState;
use Antevemus\ASpecification\FeatureFlags\IFeatureFlagErrorReporter;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

/**
 * CachedRuleStateDocumentMatrixCatalog - A Cached Catalog of Rule States That Also Reads the State of the Document Matrix
 *
 * CachedRuleStateCatalog for a catalog that implements IDocumentMatrixStateCatalog and IRuleStateCatalog
 * (InMemoryRuleCatalog and PdoRuleCatalog: the decorator they get), still an instance of CachedRuleStateCatalog and
 * CachedRuleTypeCatalog, so that turning the cache on never takes
 * IDocumentMatrixStateCatalog::findDocumentMatrixState() away (2.18.0, forward 068, D3): it is cached like the other
 * reads, under a key of its own (`catalog.<hash>.s1`, the hash covering the name of the query, `matrix`, the scope and
 * the scenario), its entry holding the kind, the requirements in the format of findDocumentRules() and the two lists
 * (CachedRuleCatalog::cachedDocumentMatrixState()). CachedRuleCatalog::decorate() returns this class when the catalog
 * allows it.
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Cache
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class CachedRuleStateDocumentMatrixCatalog extends CachedRuleStateCatalog implements IDocumentMatrixStateCatalog
{
    /**
     * Same parameters as CachedRuleCatalog::__construct(), with a catalog that implements IDocumentMatrixStateCatalog.
     *
     * @throws InvalidArgumentException When the TTL is below 1 or the prefix is not valid
     */
    public function __construct(
        IRuleCatalog&IRuleStateCatalog&IDocumentMatrixStateCatalog $inner,
        CacheInterface $cache,
        int $ttl = self::DEFAULT_TTL,
        ?ICatalogVersion $version = null,
        string $prefix = CacheKeys::DEFAULT_PREFIX,
        string $catalogId = 'default',
        ?IFeatureFlagErrorReporter $reporter = null
    ) {
        parent::__construct($inner, $cache, $ttl, $version, $prefix, $catalogId, $reporter);
    }

    /** {@inheritdoc} */
    public function findDocumentMatrixState(string $scope, ?string $scenario = null): DocumentMatrixState
    {
        return $this->cachedDocumentMatrixState($scope, $scenario);
    }
}
