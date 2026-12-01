<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Cache;

use Closure;
use InvalidArgumentException;

/**
 * MemoizedCatalogVersion - The Version of the Catalog, Read Once per Window of Seconds
 *
 * CachedRuleCatalog reads its ICatalogVersion on every call, so that a change of the catalog is seen at once by every
 * node; the price is one light query per read (PdoCatalogVersion: one per table), and a page that reads hundreds of
 * rules pays it hundreds of times, more than the reads the cache spares. This decorator (2.17.0, forward 066, D6)
 * reads the version of the catalog it wraps and gives the same value back for up to `$seconds` seconds, or until
 * forget(); with 0 it reads on every call, as without it.
 *
 * - The cost: within the window, a change of the catalog made by another node is seen only when the window ends (or
 *   after forget() on this instance, or after CachedRuleCatalog::invalidate(), which every node reads on its next
 *   call). Under PHP-FPM an instance lives one request, so a short window (a few seconds) already turns the version
 *   reads of a request into one; a long window only makes sense in a long-running process (a worker, a relay), where
 *   it bounds how long a change goes unseen.
 * - A failure is never memoized: the next call reads again, and the failure reaches the caller as without the
 *   decorator (CachedRuleCatalog then sends the read to the catalog and reports it).
 * - The clock is injectable (seconds as an int or a float; microtime(true) by default). A clock that goes back ends
 *   the window.
 *
 * <code>
 * $version = new MemoizedCatalogVersion(PdoCatalogVersion::forRuleCatalog($pdo, $rules, 'updated_at'), seconds: 5);
 * $catalog = CachedRuleCatalog::decorate($rules, $cache, ttl: 60, version: $version);
 * </code>
 *
 * @version    2.17.0
 * @package    Antevemus\ASpecification
 * @subpackage Cache
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class MemoizedCatalogVersion implements ICatalogVersion
{
    private readonly Closure $clock;

    private ?string $value = null;

    private float $readAt = 0.0;

    /**
     * @param ICatalogVersion $inner The version read when the window ended
     * @param int $seconds How long a value read is given back (>= 0; 0 = read on every call)
     * @param (Closure(): (int|float))|null $clock Current time in seconds (default: microtime(true))
     * @throws InvalidArgumentException When the window is negative
     */
    public function __construct(private readonly ICatalogVersion $inner, private readonly int $seconds, ?Closure $clock = null)
    {
        if ($seconds < 0) {
            throw new InvalidArgumentException(sprintf('The window of a memoized catalog version must be at least 0 seconds, %d given.', $seconds));
        }
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * {@inheritdoc}
     *
     * The value read within the last `$seconds` seconds, or a new read of the wrapped version.
     *
     * @throws \Throwable The failure of the wrapped version, never memoized
     */
    public function catalogVersion(): string
    {
        if ($this->seconds === 0) {
            return $this->inner->catalogVersion();
        }
        $now = (float) ($this->clock)();
        if ($this->value !== null && $now >= $this->readAt && $now - $this->readAt < $this->seconds) {
            return $this->value;
        }
        $this->value = null;
        $value = $this->inner->catalogVersion();
        $this->value = $value;
        $this->readAt = $now;

        return $value;
    }

    /** Drops the value read: the next call reads the wrapped version. */
    public function forget(): void
    {
        $this->value = null;
    }

    /** The wrapped version. */
    public function getInner(): ICatalogVersion
    {
        return $this->inner;
    }

    /** The window, in seconds. */
    public function getSeconds(): int
    {
        return $this->seconds;
    }
}
