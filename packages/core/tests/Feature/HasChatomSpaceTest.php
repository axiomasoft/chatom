<?php

declare(strict_types=1);

use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Models\Concerns\HasChatomSpace;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Illuminate\Support\Facades\Schema;

/**
 * Focused D13 coverage of the HasChatomSpace concern through a thin per-space
 * subclass of the shipped Message model. The smoke (SpaceAwareModelTest) proves
 * the demo registry entry resolves its table and persists; here we pin the SEAM itself —
 * the chatomIdStrategyKey() override that ties the per-space key strategy to the
 * declared space, and the inertness of the concern on the base default-space
 * models.
 *
 * The 'probe' space is registered into the container singleton the concern reads
 * (app(SpaceRegistry::class)) and its prefixed tables are built directly so a
 * ProbeMessage can actually be created and its key inspected. RefreshDatabase is
 * intentionally absent: probe_chat_* must coexist with the shipped chatom_*
 * schema to prove physical isolation, and the per-space tables are torn down in
 * afterEach.
 */
function registerProbeSpace(?string $idStrategy = null): Space
{
    $space = (new Space)->id('probe')->tablePrefix('probe_chat');

    if ($idStrategy !== null) {
        $space->idStrategy($idStrategy);
    }

    $registry = new SpaceRegistry;
    $registry = spaceRegistryFixture($registry, $space);
    $space = $registry->get($space->getId());
    app()->instance(SpaceRegistry::class, $registry);

    return $space;
}

afterEach(function (): void {
    foreach (['receipts', 'mentions', 'pins', 'attachments', 'reactions', 'messages', 'members', 'channels'] as $entity) {
        Schema::dropIfExists("probe_chat_{$entity}");
    }
});

// ---------------------------------------------------------------------------
// getTable() — resolves through the declared space, base entity key
// ---------------------------------------------------------------------------

it('resolves getTable() through the declared space for a per-space Message subclass', function (): void {
    registerProbeSpace();

    expect((new ProbeMessage)->getTable())->toBe('probe_chat_messages');
});

it('leaves the base Message and Channel on the shared default-space schema', function (): void {
    // The registered probe space must not bleed into the base models, which do
    // NOT use HasChatomSpace — physical isolation between spaces (D13).
    registerProbeSpace();

    $message = config('chatom.models.message');
    $channel = config('chatom.models.channel');

    expect((new $message)->getTable())->toBe('chatom_messages')
        ->and((new $message)->getTable())->toBe(config('chatom.table_names.messages'))
        ->and((new $channel)->getTable())->toBe('chatom_channels')
        ->and((new $channel)->getTable())->toBe(config('chatom.table_names.channels'));
});

// ---------------------------------------------------------------------------
// chatomIdStrategyKey() seam — per-space key strategy beats the global default
// ---------------------------------------------------------------------------

it('configures the key type from the space id strategy, not the global default', function (): void {
    // Global default stays uuid7; an explicit ulid space must override it, proving
    // the chatomIdStrategyKey() override drives initializeHasChatomKey().
    registerProbeSpace(idStrategy: 'ulid');

    $message = new ProbeMessage;

    expect($message->getKeyType())->toBe('string')
        ->and($message->getIncrementing())->toBeFalse();
});

it('generates a ulid key on create under an explicit ulid space strategy', function (): void {
    ChatomConfig::set('chatom.ids.default', 'uuid7');
    $space = registerProbeSpace(idStrategy: 'ulid');

    (new SchemaFixtures)->migrate($space);

    // actor_id columns follow the space's own id strategy too (char(26) here), so
    // the fixture must be ULID-shaped — a 36-char dashed uuid does not fit.
    $channel = ProbeChannel::query()->create([
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    ]);

    $message = ProbeMessage::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        'type' => MessageType::Regular,
        'status' => 'sent',
    ]);

    // A 26-char Crockford base32 ulid, NOT a 36-char dashed uuid.
    expect($message->getKey())->toBeString()
        ->and($message->getKey())->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/')
        ->and($message->getKey())->not->toContain('-')
        ->and(strlen((string) $message->getKey()))->toBe(26);
});

it('generates a uuid7 key on create when the space inherits the global default', function (): void {
    // No idStrategy on the space -> idStrategyKey() falls back to config default.
    ChatomConfig::set('chatom.ids.default', 'uuid7');
    $space = registerProbeSpace();

    (new SchemaFixtures)->migrate($space);

    $channel = ProbeChannel::query()->create([
        'type' => 'group',
        'created_by_type' => 'user', 'created_by_id' => 'd3d4e2cb-8e0c-ea66-8cc2-1379ac3a7686',
    ]);

    expect($channel->getKey())->toBeString()
        // a v7 uuid is a 36-char dashed string with version nibble 7
        ->and($channel->getKey())->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[0-9a-f]{4}-[0-9a-f]{12}$/');
});

it('keeps an auto-increment integer key under a bigint space strategy', function (): void {
    ChatomConfig::set('chatom.ids.default', 'uuid7');
    registerProbeSpace(idStrategy: 'bigint');

    $message = new ProbeMessage;

    expect($message->getKeyType())->toBe('int')
        ->and($message->getIncrementing())->toBeTrue();
});

// ---------------------------------------------------------------------------
// Inert fallback — a HasChatomSpace user with NO declared space
// ---------------------------------------------------------------------------

it('falls back to parent resolution when the concern declares no space', function (): void {
    // SpacelessMessage uses the concern but declares no $chatomSpace; the concern
    // is inert and table + key strategy come from the inherited default-space
    // behaviour. The probe registry must not affect it.
    registerProbeSpace(idStrategy: 'ulid');
    ChatomConfig::set('chatom.ids.default', 'uuid7');

    $message = new SpacelessMessage;

    expect($message->getTable())->toBe('chatom_messages')
        ->and($message->getKeyType())->toBe('string')
        ->and($message->getIncrementing())->toBeFalse();
});

/**
 * Thin per-space models for the 'probe' space — exactly what chatom:make-space
 * scaffolds: a base-model subclass with HasChatomSpace plus the space and entity
 * it belongs to.
 */

/**
 * A concern user that declares NO space — the inert fallback path: getTable() and
 * the key strategy must defer to the inherited default-space behaviour.
 */
