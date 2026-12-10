<?php

declare(strict_types=1);

namespace Antevemus\ASpecification\Auditing;

/**
 * StaticAuditActorProvider - A Fixed Actor and Context
 *
 * Since 2.20.0 (forward 070, D7): for tests, command-line tools and jobs that write as one known actor.
 *
 * @version    2.20.0
 * @package    Antevemus\ASpecification
 * @subpackage Auditing
 * @author     Heliton Junior (CTO) - <contato@antevemus.com.br>
 * @copyright  Copyright (c) 2025-2026 Antevemus Soluções Inovadoras em TI Ltda.
 * @license    MIT
 */
final readonly class StaticAuditActorProvider implements IAuditActorProvider
{
    /**
     * @param array<string, string> $context
     */
    public function __construct(
        private ?string $actor = null,
        private array $context = []
    ) {
    }

    public function actor(): ?string
    {
        return $this->actor;
    }

    public function context(): array
    {
        return $this->context;
    }
}
