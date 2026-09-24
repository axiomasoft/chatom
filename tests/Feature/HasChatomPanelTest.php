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
 * Focused D13 coverage of the HasChatomPanel concern through a thin per-panel
 * subclass of the shipped Message model. The smoke (PanelAwareModelTest) proves
 * the demo panel resolves its table and persists; here we pin the SEAM itself —
 * the chatomIdStrategyKey() override that ties the per-panel key strategy to the
 * declared panel, and the inertness of the concern on the base default-panel
 * models.
 *
 * The 'probe' panel is registered into the container singleton the concern reads
 * (app(PanelRegistry::class)) and its prefixed tables are built directly so a
 * ProbeMessage can actually be created and its key inspected. RefreshDatabase is
 * intentionally absent: probe_chat_* must coexist with the shipped chatom_*
 * schema to prove physical isolation, and the per-panel tables are torn down in
 * afterEach.
 */
function registerProbePanel(?string $idStrategy = null): Panel
{
    $panel = (new Panel)->id('probe')->tablePrefix('probe_chat');

    if ($idStrategy !== null) {
        $panel->idStrategy($idStrategy);
    }

    $registry = new PanelRegistry;
    $registry->register($panel);
    app()->instance(PanelRegistry::class, $registry);

    return $panel;
}

afterEach(function (): void {
    foreach (['receipts', 'mentions', 'pins', 'attachments', 'reactions', 'messages', 'members', 'channels'] as $entity) {
        Schema::dropIfExists("probe_chat_{$entity}");
    }
});

// ---------------------------------------------------------------------------
// getTable() — resolves through the declared panel, base entity key
// ---------------------------------------------------------------------------

it('resolves getTable() through the declared panel for a per-panel Message subclass', function (): void {
    registerProbePanel();

    expect((new ProbeMessage)->getTable())->toBe('probe_chat_messages');
});

it('leaves the base Message and Channel on the shared default-panel schema', function (): void {
    // The registered probe panel must not bleed into the base models, which do
    // NOT use HasChatomPanel — physical isolation between panels (D13).
    registerProbePanel();

    expect((new Message)->getTable())->toBe('chatom_messages')
        ->and((new Message)->getTable())->toBe(config('chatom.table_names.messages'))
        ->and((new Channel)->getTable())->toBe('chatom_channels')
        ->and((new Channel)->getTable())->toBe(config('chatom.table_names.channels'));
});

// ---------------------------------------------------------------------------
// chatomIdStrategyKey() seam — per-panel key strategy beats the global default
// ---------------------------------------------------------------------------

it('configures the key type from the panel id strategy, not the global default', function (): void {
    // Global default stays uuid7; an explicit ulid panel must override it, proving
    // the chatomIdStrategyKey() override drives initializeHasChatomKey().
    registerProbePanel(idStrategy: 'ulid');

    $message = new ProbeMessage;

    expect($message->getKeyType())->toBe('string')
        ->and($message->getIncrementing())->toBeFalse();
});

it('generates a ulid key on create under an explicit ulid panel strategy', function (): void {
    config()->set('chatom.ids.default', 'uuid7');
    $panel = registerProbePanel(idStrategy: 'ulid');

    (new PanelTablesBuilder)->createAll($panel);

    // actor_id columns follow the panel's own id strategy too (char(26) here), so
    // the fixture must be ULID-shaped — a 36-char dashed uuid does not fit.
    $channel = ProbeChannel::query()->create([
        'type' => 'group',
        'created_by' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    ]);

    $message = ProbeMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        'type' => MessageType::Regular,
        'status' => 'sent',
    ]);

    // A 26-char Crockford base32 ulid, NOT a 36-char dashed uuid.
    expect($message->getKey())->toBeString()
        ->and($message->getKey())->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($message->getKey())->not->toContain('-')
        ->and(strlen((string) $message->getKey()))->toBe(26);
});

it('generates a uuid7 key on create when the panel inherits the global default', function (): void {
    // No idStrategy on the panel -> idStrategyKey() falls back to config default.
    config()->set('chatom.ids.default', 'uuid7');
    $panel = registerProbePanel();

    (new PanelTablesBuilder)->createAll($panel);

    $channel = ProbeChannel::query()->create([
        'type' => 'group',
        'created_by' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    expect($channel->getKey())->toBeString()
        // a v7 uuid is a 36-char dashed string with version nibble 7
        ->and($channel->getKey())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/');
});

it('keeps an auto-increment integer key under a bigint panel strategy', function (): void {
    config()->set('chatom.ids.default', 'uuid7');
    registerProbePanel(idStrategy: 'bigint');

    $message = new ProbeMessage;

    expect($message->getKeyType())->toBe('int')
        ->and($message->getIncrementing())->toBeTrue();
});

// ---------------------------------------------------------------------------
// Inert fallback — a HasChatomPanel user with NO declared panel
// ---------------------------------------------------------------------------

it('falls back to parent resolution when the concern declares no panel', function (): void {
    // PanellessMessage uses the concern but declares no $chatomPanel; the concern
    // is inert and table + key strategy come from the inherited default-panel
    // behaviour. The probe registry must not affect it.
    registerProbePanel(idStrategy: 'ulid');
    config()->set('chatom.ids.default', 'uuid7');

    $message = new PanellessMessage;

    expect($message->getTable())->toBe('chatom_messages')
        ->and($message->getKeyType())->toBe('string')
        ->and($message->getIncrementing())->toBeFalse();
});

/**
 * Thin per-panel models for the 'probe' panel — exactly what chatom:make-panel
 * scaffolds: a base-model subclass with HasChatomPanel plus the panel and entity
 * it belongs to.
 */
class ProbeChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'probe';

    protected string $chatomEntity = 'channels';
}

class ProbeMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'probe';

    protected string $chatomEntity = 'messages';
}

/**
 * A concern user that declares NO panel — the inert fallback path: getTable() and
 * the key strategy must defer to the inherited default-panel behaviour.
 */
class PanellessMessage extends Message
{
    use HasChatomPanel;
}
