<?php

declare(strict_types=1);

use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\CapabilityRegistry;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Data\StorageSettings;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Internal\NodeRegistry;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\DefaultSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function coreOnlyPrefix(): string
{
    return 'coreonly_cap';
}

function coreOnlyRegisterSpace(Space $space): void
{
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $space);

    app()->instance(SpaceRegistry::class, $registry);
    app()->instance(
        CapabilityRegistry::class,
        CapabilityCompiler::compile(
            spaces: $registry,
            nodes: app(NodeRegistry::class),
            config: ['models' => app(StorageSettings::class)->models, 'table_names' => app(StorageSettings::class)->tables],
        ),
    );
}

afterEach(function (): void {
    $prefix = coreOnlyPrefix();
    $space = spaceRegistryFixture(app(SpaceRegistry::class), (new Space)->id('coreonly')->tablePrefix($prefix))->get('coreonly');

    if (Schema::hasTable($prefix.'_space_state')) {
        (new SchemaFixtures)->rollback($space);
    }
});

it('serves nonempty history without querying the attachments table of a space with the feature off (N11)', function (): void {
    $prefix = coreOnlyPrefix();
    $space = (new Space)
        ->id('coreonly')
        ->tablePrefix($prefix)
        ->feature('attachments', false)
        ->models([
            'channel' => CoreOnlyCapChannel::class,
            'message' => CoreOnlyCapMessage::class,
        ]);

    $space = materializeSpaceFixture($space);
    coreOnlyRegisterSpace($space);
    (new SchemaFixtures)->migrate($space);

    // Every space has the same schema whatever its features: the table exists but is never queried.
    expect(Schema::hasTable("{$prefix}_attachments"))->toBeTrue();

    $channel = CoreOnlyCapChannel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
    ]);

    app(MessageRepository::class)->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
        'type' => MessageType::Regular,
        'body' => 'hello',
        'status' => MessageStatus::Sent,
    ], space: 'coreonly');

    $queries = [];
    DB::listen(static function (object $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $history = app(MessageRepository::class)
        ->getHistory((string) $channel->getKey(), space: 'coreonly');

    expect($history->items())->toHaveCount(1);

    $attachmentQueries = array_filter(
        $queries,
        static fn (string $sql): bool => str_contains(strtolower($sql), "{$prefix}_attachments"),
    );

    expect($attachmentQueries)->toBeEmpty();
});

it('reports disabled attachments in compiled capability state and diagnostics', function (): void {
    $definitions = app(RuntimeDefinitions::class);

    // The forum declares no file model, so its files stay off until the host binds one (chatom-forum.models).
    expect($definitions->capabilities->forSpace('default')->state('attachments'))->toBe(CapabilityState::Enabled)
        ->and($definitions->capabilities->forSpace('forum')->state('attachments'))->toBe(CapabilityState::Disabled);

    $disabledSpace = (new Space)->id('bare')->feature('attachments', false);
    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $disabledSpace);

    $capabilities = CapabilityCompiler::compile(
        spaces: $registry,
        nodes: NodeRegistry::fromGraph($definitions->plugins),
        config: ['models' => app(StorageSettings::class)->models, 'table_names' => app(StorageSettings::class)->tables],
        definitions: $definitions->plugins->capabilities,
    );

    expect($capabilities->forSpace('bare')->state('attachments'))
        ->toBe(CapabilityState::Disabled)
        ->and($capabilities->forSpace('bare')->allowsRead('attachments'))->toBeFalse();
});

it('does not treat disabled attachments as readable in the capability registry', function (): void {
    $space = (new DefaultSpaceProvider)->space(new Space)->feature('attachments', false);
    coreOnlyRegisterSpace($space);

    expect(app(CapabilityRegistry::class)->forSpace('default')->allowsRead('attachments'))
        ->toBeFalse();
});

class CoreOnlyCapChannel extends Channel
{
    use HasChatomSpace;

    protected string $chatomSpace = 'coreonly';

    protected string $chatomEntity = 'channels';
}

class CoreOnlyCapMessage extends Message
{
    use HasChatomSpace;

    protected string $chatomSpace = 'coreonly';

    protected string $chatomEntity = 'messages';
}
