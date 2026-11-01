<?php

declare(strict_types=1);

namespace AgenTools\Chatom\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

final class LifecycleSchema implements SchemaComponent
{
    public function id(): string
    {
        return 'agentools_chatom';
    }

    public function tables(): array
    {
        return ['agentools_sources', 'agentools_cleanup_receipts'];
    }

    public function steps(): array
    {
        return ['2026_10_31_000001_create_agentools_lifecycle' => CreateLifecycle::class];
    }

    public function dependsOn(): array
    {
        return ['core'];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}
