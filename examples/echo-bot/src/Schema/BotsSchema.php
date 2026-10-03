<?php

declare(strict_types=1);

namespace Acme\EchoBot\Schema;

use Acme\EchoBot\Schema\Steps\V1_CreateBots;
use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;

final readonly class BotsSchema implements SchemaComponent
{
    public function id(): string
    {
        return 'acme_bots';
    }

    public function tables(): array
    {
        return ['bots'];
    }

    public function steps(): array
    {
        return ['2026_10_03_000001_create_bots' => V1_CreateBots::class];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return $space->id === 'default';
    }
}
