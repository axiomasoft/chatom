<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Messages\Models\Message;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\StagedAttachment;
use Chatom\VoiceMessage\Testing\FakeAttachmentProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

/**
 * End-to-end read-back of the waveform peak envelope (extends the
 * attachment-resolvability proof of SendMessageAttachmentsTest). A message carrying a chatom.voice-message node
 * (attachmentIndex 0) + a Voice AttachmentData whose meta carries the server-probed
 * duration_ms AND waveform_peaks (+ waveform_version) persists inside the send
 * transaction, and a read-back through MessageResource resolves the node's
 * attachmentIndex to the persisted attachment — exposing meta.waveform_peaks (64 ints),
 * meta.waveform_version and meta.duration_ms.
 *
 * This is the acceptance the slice-2b player depends on: peaks are readable off a
 * read-back message, not only off the live upload response. Mirrors
 * SendMessageAttachmentsTest's harness (SQLite default space + Null broadcast; the
 * harness binds FakeAttachmentProbe app-wide).
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : waveformSender($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return waveformSender($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

function waveformSender(string|int $id = '136304e6-b54e-b7f0-ba31-897fcb5d783a'): Actor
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
            return 'Sender '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function waveformChannel(Actor $sender): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId(),
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function waveformService(): MessageService
{
    return app(MessageService::class);
}

/**
 * The MessageResource payload for a re-read message (the same whenLoaded('attachments')
 * path a history read-back uses), fully materialised into arrays.
 *
 * @return array<string, mixed>
 */
function waveformReadBack(Message $message): array
{
    $fresh = $message->fresh();
    $fresh->load('attachments');

    /** @var array<string, mixed> $data */
    $data = MessageResource::make(app(MessageViewMapper::class)->map($fresh, app(ScopeResolver::class)->spaceFromModel($fresh)))->response(Request::create('/'))->getData(true)['data'];

    return $data;
}

// ===========================================================================
// read-back e2e — a chatom.voice-message node's attachmentIndex resolves on read-back
// to the persisted attachment carrying duration_ms + waveform_peaks + version.
// ===========================================================================

it('resolves a chatom.voice-message node on read-back to the persisted attachment carrying the waveform envelope', function (): void {
    $sender = waveformSender();
    $channel = waveformChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.voice-message',
                    'instanceId' => 'v-1',
                    'version' => 1,
                    'fallbackText' => '[voice]',
                    'data' => ['attachmentIndex' => 0],
                ],
            ],
        ],
    ]);

    $message = waveformService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
        contributions: ['attachments' => [
            StagedAttachment::forSend(new AttachmentData(
                type: AttachmentType::Voice,
                url: 'https://cdn.test/note.ogg',
                sizeBytes: 4096,
                name: 'note.ogg',
                // The upload probe filled BOTH the duration and the peak envelope
                // (FakeAttachmentProbe canned values) — persisted AS-IS here.
                meta: [
                    'duration_ms' => FakeAttachmentProbe::DURATION_MS,
                    'waveform_peaks' => FakeAttachmentProbe::WAVEFORM_PEAKS,
                    'waveform_version' => FakeAttachmentProbe::WAVEFORM_VERSION,
                ],
            ), $sender, $channel),
        ]],
    ));

    $payload = waveformReadBack($message);

    // The voice node carries attachmentIndex 0...
    $voiceNode = collect($payload['nodes'])
        ->first(fn (array $ext): bool => ($ext['type'] ?? null) === 'chatom.voice-message');

    expect($voiceNode)->not->toBeNull()
        ->and($voiceNode['data']['attachmentIndex'])->toBe(0);

    // ...which resolves into the read-back attachments[], meta carrying the full
    // slice-2a envelope the slice-2b player scrubs.
    $referenced = $payload['attachments'][$voiceNode['data']['attachmentIndex']];

    expect($referenced['type'])->toBe('voice')
        ->and($referenced['meta']['duration_ms'])->toBe(FakeAttachmentProbe::DURATION_MS)
        ->and($referenced['meta']['waveform_version'])->toBe(1)
        ->and($referenced['meta']['waveform_peaks'])->toBe(FakeAttachmentProbe::WAVEFORM_PEAKS)
        ->and($referenced['meta']['waveform_peaks'])->toHaveCount(64);

    // Peaks survive the JSON round-trip as ints in 0..100 (not stringified).
    foreach ($referenced['meta']['waveform_peaks'] as $peak) {
        expect($peak)->toBeInt()
            ->toBeGreaterThanOrEqual(0)
            ->toBeLessThanOrEqual(100);
    }
});

it('exposes the waveform peaks on a history read-back over HTTP', function (): void {
    $sender = waveformSender('717982dd-6ff5-72fd-8e4c-2d9ceb205148');
    $channel = waveformChannel($sender);

    $document = MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.voice-message',
                    'instanceId' => 'v-http',
                    'version' => 1,
                    'fallbackText' => '[voice]',
                    'data' => ['attachmentIndex' => 0],
                ],
            ],
        ],
    ]);

    waveformService()->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: $document,
        contributions: ['attachments' => [
            StagedAttachment::forSend(new AttachmentData(
                type: AttachmentType::Voice,
                url: 'https://cdn.test/http.ogg',
                sizeBytes: 4096,
                name: 'http.ogg',
                meta: [
                    'duration_ms' => FakeAttachmentProbe::DURATION_MS,
                    'waveform_peaks' => FakeAttachmentProbe::WAVEFORM_PEAKS,
                    'waveform_version' => FakeAttachmentProbe::WAVEFORM_VERSION,
                ],
            ), $sender, $channel),
        ]],
    ));

    $response = $this->getJson(
        route('chatom.messages.index', ['channel' => $channel->getKey()]),
        ['X-Chatom-Actor' => '717982dd-6ff5-72fd-8e4c-2d9ceb205148'],
    )->assertOk();

    $response->assertJsonPath('data.0.attachments.0.meta.waveform_peaks', FakeAttachmentProbe::WAVEFORM_PEAKS)
        ->assertJsonPath('data.0.attachments.0.meta.waveform_version', 1)
        ->assertJsonPath('data.0.attachments.0.meta.duration_ms', FakeAttachmentProbe::DURATION_MS);
});
