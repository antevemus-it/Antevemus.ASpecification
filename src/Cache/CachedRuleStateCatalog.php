<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Cache;

use Antevemus\ASpecification\Contracts\Engine\IRuleCatalog;
use Antevemus\ASpecification\Contracts\Engine\IRuleStateCatalog;
use Antevemus\ASpecification\FeatureFlags\IFeatureFlagErrorReporter;
use InvalidArgumentException;
use Psr\SimpleCache\CacheInterface;

/**
 * CachedRuleStateCatalog - A Cached Catalog That Also Reads the Rules of a Type With the Inactive Ones
 *
 * CachedRuleTypeCatalog for a catalog that implements IRuleStateCatalog (InMemoryRuleCatalog, PdoRuleCatalog), so
 * that turning the cache on never takes RulePrecedence::findRuleState() away (2.17.0, forward 066, D3):
 * findRulesByTypeWithInactive() is cached like the other reads, under a key of its own (`catalog.<hash>.s1`, the hash
 * covering the name of the query, the scope, the type, the reserved filters and the day of
 * PdoRuleCatalog::withAsOf()), in the format of the other rule entries (the `active` flag of each rule included).
 * Filters the catalog would refuse are not cached: the call goes to the catalog, which refuses them as before.
 * CachedRuleCatalog::decorate() returns this class when the catalog allows it.
 *
 * Since 2.18.0 (forward 068, D3) the class is no longer final: CachedRuleStateDocumentMatrixCatalog extends it for a
 * catalog that also implements IDocumentMatrixStateCatalog (InMemoryRuleCatalog and PdoRuleCatalog), so that their
 * decorator is still an instance of this class. Nothing else changed.
 *
 * @version    2.18.0
 * @package    Antevemus\ASpecification
 * @subpackage Cache
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
class CachedRuleStateCatalog extends CachedRuleTypeCatalog implements IRuleStateCatalog
{
    /**
     * Same parameters as CachedRuleCatalog::__construct(), with a catalog that implements IRuleStateCatalog.
     *
     * @throws InvalidArgumentException When the TTL is below 1 or the prefix is not valid
     */
    public function __construct(
        IRuleCatalog&IRuleStateCatalog $inner,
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
    public function findRulesByTypeWithInactive(string $scope, string $ruleType, array $filters = []): array
    {
        /** @var IRuleCatalog&IRuleStateCatalog $inner */
        $inner = $this->inner;
        $load = static fn(): array => $inner->findRulesByTypeWithInactive($scope, $ruleType, $filters);
        $applicability = self::applicability($filters);
        if ($applicability === null) {
            return $load();
        }

        return $this->cachedRules('state', array_merge([$scope, $ruleType], $applicability), $load);
    }
}
