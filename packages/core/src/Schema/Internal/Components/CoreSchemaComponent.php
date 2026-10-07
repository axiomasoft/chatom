<?php

declare(strict_types=1);

namespace Chatom\Schema\Internal\Components;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Schema\Internal\Steps\V1;
use Chatom\Schema\Internal\Steps\V2;

/** Core tables of every space. The step list is append-only (catalog: research/P07-design.md §3.3). */
final class CoreSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'core';
    }

    public function tables(): array
    {
        return ['space_state', 'channels', 'members', 'messages', 'reactions', 'pins', 'mentions', 'receipts', 'outbox'];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000001_create_space_state' => V1\CreateSpaceState::class,
            '2026_10_01_000002_create_channels' => V1\CreateChannels::class,
            '2026_10_01_000003_create_members' => V1\CreateMembers::class,
            '2026_10_01_000004_create_messages' => V1\CreateMessages::class,
            '2026_10_01_000005_create_reactions' => V1\CreateReactions::class,
            '2026_10_01_000006_create_pins' => V1\CreatePins::class,
            '2026_10_01_000007_create_mentions' => V1\CreateMentions::class,
            '2026_10_01_000008_create_receipts' => V1\CreateReceipts::class,
            '2026_10_01_000009_create_outbox' => V1\CreateOutbox::class,
            '2026_10_07_000001_drop_reply_count' => V2\DropReplyCount::class,
        ];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}
