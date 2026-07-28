<?php

declare(strict_types=1);

use Chatom\Enums\Messages\MessageType;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Messages\Message;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Schema\PanelTablesBuilder;
use Illuminate\Support\Facades\Schema;

/**
 * Proves the D13 panel-aware mechanic: a CONCRETE per-panel model (a thin
 * subclass of a Chatom\Models\* base that declares $chatomPanel) resolves its
 * table and key strategy through the PanelRegistry instead of the shared
 * default-panel config — without a runtime $table footgun.
 *
 * A prefixed panel ('demo' -> demo_chat_*) is registered into the container
 * registry and its tables are built via PanelTablesBuilder; the per-panel models
 * then read/write that prefixed schema. RefreshDatabase is intentionally absent:
 * the panel tables are created directly so they coexist with the shipped
 * chatom_* schema and prove physical isolation between panels.
 */
beforeEach(function (): void {
    $this->panel = (new Panel)->id('demo')->tablePrefix('demo_chat');

    $registry = new PanelRegistry;
    $registry->register($this->panel);
    app()->instance(PanelRegistry::class, $registry);

    (new PanelTablesBuilder)->createAll($this->panel);
});

afterEach(function (): void {
    (new PanelTablesBuilder)->dropAll($this->panel);
});

it('resolves getTable() through the panel for a per-panel model', function (): void {
    expect((new DemoChannel)->getTable())->toBe('demo_chat_channels')
        ->and((new DemoMessage)->getTable())->toBe('demo_chat_messages');
});

it('leaves the base default-panel models on the shared schema', function (): void {
    // The base models do NOT use HasChatomPanel, so the registered demo panel
    // must not change where they write — physical isolation between panels.
    expect((new Channel)->getTable())->toBe(config('chatom.table_names.channels'))
        ->and((new Message)->getTable())->toBe(config('chatom.table_names.messages'));
});

it('persists a per-panel model into the prefixed table', function (): void {
    $channel = DemoChannel::query()->create([
        'type' => 'group',
        'created_by' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    expect($channel->getKey())->toBeString()->not->toBeEmpty()
        ->and(Schema::hasTable('demo_chat_channels'))->toBeTrue();

    $message = DemoMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
        'type' => MessageType::Regular,
        'status' => 'sent',
    ]);

    // The row physically lives in the prefixed table, queried via the per-panel
    // model — the binding the registry resolved is real, not just a string.
    expect(DemoMessage::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(DemoMessage::query()->getQuery()->from)->toBe('demo_chat_messages');
});

it('follows an explicit per-panel id strategy regardless of the global default', function (): void {
    config()->set('chatom.ids.default', 'bigint');

    $panel = (new Panel)->id('ulidpanel')->tablePrefix('ulidpanel_chat')->idStrategy('ulid');

    $registry = new PanelRegistry;
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);

    expect((new UlidPanelChannel)->getKeyType())->toBe('string')
        ->and((new UlidPanelChannel)->getIncrementing())->toBeFalse();
});

/**
 * Thin per-panel models for the test, exactly what chatom:make-panel scaffolds:
 * a base-model subclass with HasChatomPanel plus the panel and entity it belongs
 * to. getTable() and the key strategy resolve through the registry.
 */
class DemoChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'demo';

    protected string $chatomEntity = 'channels';
}

class DemoMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'demo';

    protected string $chatomEntity = 'messages';
}

class UlidPanelChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'ulidpanel';

    protected string $chatomEntity = 'channels';
}
