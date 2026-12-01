<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\RateLimiting;

use Throwable;

/**
 * InMemoryRateLimitErrorReporter - Keeps the Reported Failures in a List
 *
 * An IRateLimitErrorReporter for tests and diagnostics (2.19.0, forward 069, D5): every report becomes one entry of
 * entries(), in order (the shape of InMemoryFeatureFlagErrorReporter).
 *
 * @version    2.19.0
 * @package    Antevemus\ASpecification
 * @subpackage RateLimiting
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final class InMemoryRateLimitErrorReporter implements IRateLimitErrorReporter
{
    /** @var list<array{policy: string, error: Throwable}> */
    private array $entries = [];

    /** {@inheritdoc} */
    public function report(string $policy, Throwable $error): void
    {
        $this->entries[] = ['policy' => $policy, 'error' => $error];
    }

    /**
     * The reported failures, oldest first.
     *
     * @return list<array{policy: string, error: Throwable}>
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /** Forgets every entry. */
    public function clear(): void
    {
        $this->entries = [];
    }
}
