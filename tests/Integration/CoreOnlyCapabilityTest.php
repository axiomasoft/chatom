<?php

declare(strict_types=1);

use Chatom\Capabilities\CapabilityRegistry;
use Chatom\Capabilities\Enums\Capability;
use Chatom\Capabilities\Enums\CapabilityState;
use Chatom\Capabilities\Internal\Services\CapabilityCompiler;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\ConfigurationCompiler;
use Chatom\Documents\ExtensionRegistry;
use Chatom\Messages\Contracts\MessageRepository;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Spaces\DefaultChatPanel;
use Chatom\Spaces\Models\Concerns\HasChatomPanel;
use Chatom\Spaces\Panel;
use Chatom\Spaces\PanelRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

function coreOnlyPrefix(): string
{
    return 'coreonly_cap';
}

function coreOnlyRegisterPanel(Panel $panel): void
{
    $registry = new PanelRegistry;
    $registry->register($panel);

    app()->instance(PanelRegistry::class, $registry);
    app()->instance(
        CapabilityRegistry::class,
        CapabilityCompiler::compile(
            panels: $registry,
            extensions: app(ExtensionRegistry::class),
            config: config('chatom', []),
        ),
    );
}

afterEach(function (): void {
    $prefix = coreOnlyPrefix();
    (new PanelTablesBuilder)->dropAll((new Panel)->id('coreonly')->tablePrefix($prefix));
});

it('serves nonempty history without querying a missing attachments table (N11)', function (): void {
    $prefix = coreOnlyPrefix();
    $panel = (new Panel)
        ->id('coreonly')
        ->tablePrefix($prefix)
        ->feature('attachments', false)
        ->models([
            'channel' => CoreOnlyCapChannel::class,
            'message' => CoreOnlyCapMessage::class,
        ]);

    (new PanelTablesBuilder)->createAll($panel);
    coreOnlyRegisterPanel($panel);

    expect(Schema::hasTable("{$prefix}_attachments"))->toBeFalse();

    $channel = CoreOnlyCapChannel::query()->create([
        'type' => 'messaging',
        'created_by' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
    ]);

    app(MessageRepository::class)->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'a6048cbd-ca02-ecd4-9376-1171122c6735',
        'type' => MessageType::Regular,
        'body' => 'hello',
        'status' => MessageStatus::Sent,
    ], panel: 'coreonly');

    $queries = [];
    DB::listen(static function (object $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $history = app(MessageRepository::class)
        ->getHistory((string) $channel->getKey(), panel: 'coreonly');

    expect($history->items())->toHaveCount(1);

    $attachmentQueries = array_filter(
        $queries,
        static fn (string $sql): bool => str_contains(strtolower($sql), "{$prefix}_attachments"),
    );

    expect($attachmentQueries)->toBeEmpty();
});

it('reports disabled attachments in compiled capability state and diagnostics', function (): void {
    $definitions = ConfigurationCompiler::compile(config('chatom', []));

    expect($definitions->capabilities->forPanel('forum')->state(Capability::Attachments))
        ->toBe(CapabilityState::Enabled);

    $disabledPanel = (new Panel)->id('bare')->feature('attachments', false);
    $registry = new PanelRegistry;
    $registry->register($disabledPanel);

    $capabilities = CapabilityCompiler::compile(
        panels: $registry,
        extensions: $definitions->extensions,
        config: config('chatom', []),
    );

    expect($capabilities->forPanel('bare')->state(Capability::Attachments))
        ->toBe(CapabilityState::Disabled)
        ->and($capabilities->forPanel('bare')->allowsRead(Capability::Attachments))->toBeFalse();
});

it('does not treat disabled attachments as readable in the capability registry', function (): void {
    $panel = (new DefaultChatPanel)->resolve()->feature('attachments', false);
    coreOnlyRegisterPanel($panel);

    expect(app(CapabilityRegistry::class)->forPanel('default')->allowsRead(Capability::Attachments))
        ->toBeFalse();
});

class CoreOnlyCapChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'coreonly';

    protected string $chatomEntity = 'channels';
}

class CoreOnlyCapMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'coreonly';

    protected string $chatomEntity = 'messages';
}
