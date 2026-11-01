<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Contracts;

use AgenTools\Chatom\Data\AssistantActor;

/** Host-owned, current-tenant assistant mapping. No implicit creation or grants. */
interface AssistantDirectory
{
    /**
     * @param list<string> $ids
     * @return array<string, AssistantActor> */
    public function resolveMany(array $ids): array;
}
