<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attachments\Exceptions\AttachmentsDisabledException;
use Chatom\Attachments\Exceptions\AttachmentTooLargeException;
use Chatom\Channels\Internal\Data\CreateChannelInput;
use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptContentionException;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\VoiceMessage\Exceptions\MediaProbeUnavailableException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Drives the error-contract polish of the chatom HTTP access layer over
 * the real registered routes on SQLite + Null drivers. Two refinements are pinned:
 *
 *  - message_not_found / 404: MessageController::resolveMessage() throws the domain
 *    MessageNotFoundException (a chatom JSON contract {error, message}) for an
 *    absent message id on the PATCH/DELETE message routes, mirroring the
 *    channel_not_found / 404 already proven for channels — NOT a bare Laravel 404.
 *
 *  - action_not_allowed (403) vs channel_not_found (404): a SEATED member who
 *    lacks the management grant is refused a grant action with 403
 *    action_not_allowed, while an OUTSIDER of a private channel gets the 404 a
 *    missing channel gets, so the answer reveals nothing about the channel. The
 *    tests assert the split; the privileged actor performing the same grant action
 *    succeeds, proving the 403 is about the missing grant and not a blanket denial.
 *
 * Actor wiring mirrors HttpAccessLayerTest: a header-driven ActorProvider bound via
 * config('chatom.actors.providers') reads the acting actor identifier from X-Chatom-Actor,
 * so each request can act as a different subject (absent header => null => 401).
 */
uses(RefreshDatabase::class);

// ---------------------------------------------------------------------------
// Test actor wiring — a header-driven ActorProvider bound via config
// ---------------------------------------------------------------------------

/**
 * A minimal Actor carrying an id (local to this suite to avoid coupling to an
 * internal HTTP adapter).
 */
function errorContractActor(string|int $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(
            private readonly string|int $id,
        ) {}

        public function getChatomId(): string|int
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Actor '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

beforeEach(function (): void {
    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : errorContractActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return errorContractActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

// ---------------------------------------------------------------------------
// Helpers — request headers, routes, channel/member/message fixtures
// ---------------------------------------------------------------------------

/**
 * @return array<string, string>
 */
function errorContractHeaders(string|int $actorId): array
{
    return ['X-Chatom-Actor' => (string) $actorId];
}

function errorContractUrl(string $name, array $parameters = []): string
{
    return route('chatom.'.$name, $parameters);
}

function errorContractChannelSvc(): ChannelService
{
    return app(ChannelService::class);
}

/**
 * A persisted channel of the given type with the actor seated at the given role.
 */
function errorContractChannelWithMember(
    string|int $actorId,
    string $type = 'messaging',
    MemberRole $role = MemberRole::Member,
): Channel {
    $channel = Channel::query()->create([
        'type' => $type,
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

/**
 * Seat an additional member at the given role on an existing channel.
 */
function errorContractSeat(Channel $channel, string|int $actorId, MemberRole $role): ChannelMember
{
    return ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => $role,
        'joined_at' => now(),
        'notifications' => true,
    ]);
}

/**
 * A persisted message authored by the given sender in the given channel.
 */
function errorContractMessage(Channel $channel, string|int $senderId, string $body = 'hi'): Message
{
    return Message::query()->create([
        'channel_id' => $channel->getKey(),
        'position' => 1,
        'position_source' => 'backfill',
        'revision' => 1,
        'sender_type' => 'user', 'sender_id' => $senderId,
        'type' => MessageType::Regular,
        'status' => MessageStatus::Sent,
        'body' => $body,
    ]);
}

// ===========================================================================
// A. message_not_found — the domain 404 contract on the PATCH/DELETE message routes
// ===========================================================================

it('404s message_not_found when editing an unknown message as a channel member', function (): void {
    // The actor is a seated member, so the denial is purely "no such message".
    errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $response = $this->patchJson(
        errorContractUrl('messages.update', ['message' => '478a8386-de95-2e6b-726d-6b893744e983']),
        ['body' => 'edited', 'revision' => 1],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertStatus(404)
        ->assertJson([
            'code' => 'message_not_found',
            'detail' => 'Unknown chatom message [478a8386-de95-2e6b-726d-6b893744e983].',
        ]);
});

it('404s message_not_found when deleting an unknown message as a channel member', function (): void {
    errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $response = $this->deleteJson(
        errorContractUrl('messages.destroy', ['message' => '478a8386-de95-2e6b-726d-6b893744e983']),
        ['revision' => 1],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertStatus(404)
        ->assertJson([
            'code' => 'message_not_found',
            'detail' => 'Unknown chatom message [478a8386-de95-2e6b-726d-6b893744e983].',
        ]);
});

it('returns the SAME 404 contract form for an unknown message as for an unknown channel', function (): void {
    errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $message = $this->patchJson(
        errorContractUrl('messages.update', ['message' => '71144850-f4fb-4cc5-5fc0-ee6935badddf']),
        ['body' => 'x', 'revision' => 1],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );
    $channel = $this->getJson(
        errorContractUrl('channels.show', ['channel' => '71144850-f4fb-4cc5-5fc0-ee6935badddf']),
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    // Both are a domain JSON contract: 404 + the {error, message} envelope, the
    // error code being the snake_case of the entity that was not found.
    $message->assertStatus(404);
    $channel->assertStatus(404);

    expect(array_keys($message->json()))->toEqualCanonicalizing(array_keys($channel->json()))
        ->and(array_keys($message->json()))->toEqualCanonicalizing(['type', 'title', 'status', 'detail', 'code', 'instance'])
        ->and($message->json('code'))->toBe('message_not_found')
        ->and($channel->json('code'))->toBe('channel_not_found');
});

it('serves a domain JSON 404, not the default Laravel ModelNotFound 404', function (): void {
    errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $response = $this->deleteJson(
        errorContractUrl('messages.destroy', ['message' => 'e5671794-bf87-ebab-2a0d-5e0ded530e68']),
        ['revision' => 1],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );

    $response->assertStatus(404);

    // A bare Laravel 404 has no 'error' key (it carries {message: "..."} only); the
    // chatom contract always names a machine-readable error code.
    expect($response->json('code'))->toBe('message_not_found')
        ->and($response->json())->toHaveKey('code');
});

// ===========================================================================
// B. action_not_allowed (403, visible channel) vs channel_not_found (404, invisible channel)
// ===========================================================================

// --- B1. Grant denials on the CHANNEL routes -> action_not_allowed ----------

it('403s action_not_allowed updating a channel as a member without the update grant', function (): void {
    // messaging member grants: send/edit_own/delete_own/add_reaction — NO update_channel.
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);

    $this->patchJson(
        errorContractUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'Renamed', 'revision' => (int) $channel->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);
});

it('403s action_not_allowed deleting a channel as a member without the grant', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);

    $this->deleteJson(
        errorContractUrl('channels.destroy', ['channel' => $channel->getKey()]),
        ['revision' => (int) $channel->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);
});

it('403s action_not_allowed adding a member as a member without the add_members grant', function (): void {
    // messaging member has no add_members grant.
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);

    $this->postJson(
        errorContractUrl('channels.members.store', ['channel' => $channel->getKey()]),
        ['user_id' => 'b856b4dc-fe88-cedf-7f61-6034d4485c33', 'role' => MemberRole::Member->value],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);

    expect(ChannelMember::query()->where('actor_id', 'b856b4dc-fe88-cedf-7f61-6034d4485c33')->exists())->toBeFalse();
});

it('403s action_not_allowed removing a member as a member without the remove_members grant', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);
    errorContractSeat($channel, '96d4976b-516a-16ac-19d1-48f3b744eee1', MemberRole::Member);

    $this->deleteJson(
        errorContractUrl('channels.members.destroy', ['channel' => $channel->getKey(), 'member' => '96d4976b-516a-16ac-19d1-48f3b744eee1']),
        [],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);
});

it('403s action_not_allowed archiving a channel as a member without the grant', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);

    $this->postJson(
        errorContractUrl('channels.archive', ['channel' => $channel->getKey()]),
        ['revision' => (int) $channel->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);
});

it('403s action_not_allowed unarchiving a channel as a member without the grant', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);

    $this->postJson(
        errorContractUrl('channels.unarchive', ['channel' => $channel->getKey()]),
        ['revision' => (int) $channel->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);
});

// --- B2. Grant denials on the MESSAGE routes -> action_not_allowed ----------

it('403s action_not_allowed deleting another member message without delete_any grant', function (): void {
    // messaging member lacks delete_any_message: removing someone else's message is denied.
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);
    errorContractSeat($channel, '17aafa3d-4b44-4fe7-bd99-8a8350729460', MemberRole::Member);
    $message = errorContractMessage($channel, '17aafa3d-4b44-4fe7-bd99-8a8350729460', body: 'not yours to delete');

    $this->deleteJson(
        errorContractUrl('messages.destroy', ['message' => $message->getKey()]),
        ['revision' => (int) $message->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);

    // The message is untouched (not soft-deleted).
    expect(Message::query()->whereKey($message->getKey())->whereNull('deleted_at')->exists())->toBeTrue();
});

it('403s action_not_allowed editing another member message (not the owner)', function (): void {
    // update requires ownership first; a non-owner is denied with action_not_allowed.
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);
    errorContractSeat($channel, '17aafa3d-4b44-4fe7-bd99-8a8350729460', MemberRole::Member);
    $message = errorContractMessage($channel, '17aafa3d-4b44-4fe7-bd99-8a8350729460', body: 'not yours to edit');

    $this->patchJson(
        errorContractUrl('messages.update', ['message' => $message->getKey()]),
        ['body' => 'rewritten', 'revision' => (int) $message->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    )->assertStatus(403)
        ->assertJson(['code' => 'action_not_allowed']);

    expect($message->fresh()->body)->toBe('not yours to edit');
});

// --- B3. A private channel the outsider may not view -> 404 channel_not_found, like a missing one

it('404s channel_not_found showing a channel as an outsider', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $this->getJson(
        errorContractUrl('channels.show', ['channel' => $channel->getKey()]),
        errorContractHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('404s channel_not_found on the message index as an outsider', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $this->getJson(
        errorContractUrl('messages.index', ['channel' => $channel->getKey()]),
        errorContractHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('404s channel_not_found starting typing as an outsider', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $this->postJson(
        errorContractUrl('typing.start', ['channel' => $channel->getKey()]),
        [],
        errorContractHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

it('404s channel_not_found marking a channel read as an outsider', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging');

    $this->postJson(
        errorContractUrl('reads.store', ['channel' => $channel->getKey()]),
        [],
        errorContractHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    )->assertStatus(404)
        ->assertJson(['code' => 'channel_not_found']);
});

// --- B4. A grant denial on a visible channel (403) differs from an invisible channel (404)

it('answers a grant denial with 403 and an invisible channel with 404 (the split)', function (): void {
    $channel = errorContractChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148', type: 'messaging', role: MemberRole::Member);

    // A member lacking the grant learns the channel exists (403); an outsider does not (404).
    $grantDenied = $this->patchJson(
        errorContractUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'Nope', 'revision' => (int) $channel->fresh()->revision],
        errorContractHeaders('717982dd-6ff5-72fd-8e4c-2d9ceb205148'),
    );
    $membershipDenied = $this->getJson(
        errorContractUrl('channels.show', ['channel' => $channel->getKey()]),
        errorContractHeaders('bed945e0-718a-8762-91b2-2dd13f70586a'),
    );

    $grantDenied->assertStatus(403);
    $membershipDenied->assertStatus(404);

    expect($grantDenied->json('code'))->toBe('action_not_allowed')
        ->and($membershipDenied->json('code'))->toBe('channel_not_found');
});

// --- B5. Control: the privileged actor succeeds at the same grant actions ----

it('lets the owner update the channel — proving the 403 is the missing grant, not blanket', function (): void {
    $channel = errorContractChannelSvc()->create(new CreateChannelInput(
        type: 'messaging',
        createdBy: ActorRef::of('user', '25f2b827-1f7f-fa7e-5a33-96421f54155f'),
        name: 'Before',
    ));

    $this->patchJson(
        errorContractUrl('channels.update', ['channel' => $channel->getKey()]),
        ['name' => 'After', 'revision' => (int) $channel->fresh()->revision],
        errorContractHeaders('25f2b827-1f7f-fa7e-5a33-96421f54155f'),
    )->assertOk()
        ->assertJsonPath('data.name', 'After');

    expect($channel->fresh()->name)->toBe('After');
});

it('lets a moderator delete another member message (delete_any grant holds)', function (): void {
    // messaging moderator HAS delete_any_message.
    $channel = errorContractChannelWithMember('d9f32dfe-9070-19c5-878e-32ec0319f32c', type: 'messaging', role: MemberRole::Moderator);
    errorContractSeat($channel, '17aafa3d-4b44-4fe7-bd99-8a8350729460', MemberRole::Member);
    $message = errorContractMessage($channel, '17aafa3d-4b44-4fe7-bd99-8a8350729460', body: 'moderate me');

    $this->deleteJson(
        errorContractUrl('messages.destroy', ['message' => $message->getKey()]),
        ['revision' => (int) $message->fresh()->revision, 'scope' => 'everyone'],
        errorContractHeaders('d9f32dfe-9070-19c5-878e-32ec0319f32c'),
    )->assertNoContent();

    expect(Message::query()->whereKey($message->getKey())->whereNull('deleted_at')->exists())->toBeFalse();
});

it('renders companion failures by their own identity and transport-neutral category', function (Closure $failure, string $code, int $status): void {
    Route::get('/p04-companion-error', static function () use ($failure): never {
        throw $failure();
    })->name('chatom.p04-companion-error');

    $exception = $failure();
    $this->getJson('/p04-companion-error')->assertStatus($status)->assertJson([
        'code' => $code,
        'detail' => $status >= 500 && ! config('app.debug') ? 'An internal error occurred.' : $exception->getMessage(),
    ]);
})->with([
    'forum configuration' => [static fn () => ForumSpaceMisconfiguredException::sharedCompanionTable('forum', 'other', 'forum_topics'), 'forum.space_misconfigured', 500],
    'voice-message probe' => [static fn () => MediaProbeUnavailableException::binaryMissing(), 'voice_message.probe_unavailable', 503],
    'disabled attachments' => [static fn () => AttachmentsDisabledException::forSpace('default'), 'attachments.disabled', 422],
    'oversized attachment' => [static fn () => new AttachmentTooLargeException(maxBytes: 1, actualBytes: 2), 'attachments.too_large', 413],
]);

it('keeps domain server error details in debug and masks them in production', function (bool $debug): void {
    config(['app.debug' => $debug]);
    $exception = MediaProbeUnavailableException::binaryMissing();
    Route::get('/domain-server-failure', static function () use ($exception): never {
        throw $exception;
    })->name('chatom.domain-server-failure');
    $this->getJson('/domain-server-failure')->assertStatus(503)->assertJsonPath('detail', $debug ? $exception->getMessage() : 'An internal error occurred.');
})->with([true, false]);

it('keeps receipt contention driver diagnostics out of HTTP problems', function (bool $debug): void {
    config(['app.debug' => $debug]);
    $driver = new QueryException(
        connectionName: 'testing',
        sql: 'insert into receipt_probe (payload) values (?)',
        bindings: ['sensitive-receipt-payload'],
        previous: new PDOException('SQLSTATE[40001]: deadlock detected', 40001),
    );
    $exception = ReceiptContentionException::fromQuery($driver);
    Route::get('/receipt-contention-failure', static function () use ($exception): never {
        throw $exception;
    })->name('chatom.receipt-contention-failure');

    $response = $this->getJson('/receipt-contention-failure')
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'receipt_contention')
        ->assertJsonPath('detail', 'Receipt attempt must be retried.');

    expect($driver->getMessage())->toContain('sensitive-receipt-payload')
        ->and($exception->getPrevious())->toBe($driver)
        ->and($exception->sqlstate)->toBe('40001')
        ->and($response->getContent())->not->toContain('sensitive-receipt-payload', 'receipt_probe', 'SQLSTATE');
})->with([true, false]);
