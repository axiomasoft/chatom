<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Platform;

use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Data\AssistantActor;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Runtime\SessionBinding;
use AgenToolsPlatform\Postgres\Runtime\SessionRepository;
use Chatom\Spaces\Contracts\TenantContext;
use Closure;
use Throwable;

/** Resolve only the authenticated host session's actually bound instance; never create actors or grants. */
final readonly class PostgresAssistantDirectory implements AssistantDirectory
{
    /** @param Closure():ExecutionContext $context Current host session, reconstructed for each call. */
    public function __construct(private SessionRepository $sessions, private TenantContext $scope, private Closure $context,
        private ?TenantMapping $tenants = null) {}

    public function resolveMany(array $ids): array
    {
        try {
            $context = ($this->context)();

            if (! ($this->tenants?->matches($this->scope->current()?->value, $context)
                ?? $this->scope->current()?->value === $context->identity->tenant->value)) {
                return [];
            }
            $binding = $this->sessions->get($context);

            if (! $binding instanceof SessionBinding || ! in_array($binding->instance->value, $ids, true)) {
                return [];
            }

            return [$binding->instance->value => new AssistantActor($binding->instance->value, 'Assistant')];
        } catch (Throwable) {
            return [];
        }
    }
}
