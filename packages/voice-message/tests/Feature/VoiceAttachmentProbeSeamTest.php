<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\VoiceMessage\Testing\FakeMediaProbe;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Drives the MediaProbe seam (core probing) end-to-end through
 * the real upload route on SQLite + a faked disk, mirroring AttachmentUploadTest.
 * AttachmentService::upload routes the metadata through the injected probe, so its
 * measured facts surface in the AttachmentResource `meta`:
 *
 *   - no probe registered → meta stays [] (byte-identical core);
 *   - FakeMediaProbe (the harness default) → a Voice (audio) upload gains
 *     meta.duration_ms === 18342, while a non-audio upload passes through untouched.
 *
 * The suite base (Chatom\VoiceMessage\Tests\TestCase) binds FakeMediaProbe app-wide; the
 * no-probe case re-binds the contract to a pass-through to prove the un-probed path.
 */
uses(DatabaseMigrations::class);

function probeActor(string|int $id): Actor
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

            return $id === null || $id === '' ? null : probeActor($id);
        }

        public function resolveById(string|int $id): ?Actor
        {
            return probeActor($id);
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);

    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    ChatomConfig::set('chatom-attachments.disk', 'attachments-test');
    $this->disk = Storage::fake('attachments-test');
});

function probeChannelWithMember(string|int $actorId): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'name' => null,
        'created_by_type' => 'user', 'created_by_id' => 'c1acd519-2d4c-7b0f-b3fd-bf11e1a0542b',
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => $actorId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function probeUpload(Channel $channel, UploadedFile $file, string|int $actorId)
{
    return test()->postJson(
        route('chatom.channels.attachments', ['channel' => $channel->getKey()]),
        ['file' => $file],
        ['X-Chatom-Actor' => (string) $actorId],
    );
}

function probeAudioFile(): UploadedFile
{
    $samples = str_repeat("\x80", 8);
    $wave = 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '
        .pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
        .'data'.pack('V', strlen($samples)).$samples;

    return UploadedFile::fake()->createWithContent('note.wav', $wave);
}

// ===========================================================================
// 1. no probe registered — meta stays empty (core is byte-identical)
// ===========================================================================

it('leaves meta empty on an audio upload with no probe registered', function (): void {
    // Re-bind the contract over the harness fake to a pass-through: the probe seam is now inert.
    app()->bind(MediaProbe::class, static fn (): MediaProbe => new class implements MediaProbe
    {
        public function probe(UploadedFile $file, MediaKind $kind, MediaProbeResult $current): MediaProbeResult
        {
            return $current;
        }
    });

    $channel = probeChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    probeUpload($channel, probeAudioFile(), '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertCreated()
        ->assertJsonPath('data.type', MediaKind::Voice->value)
        ->assertJsonPath('data.meta', []);
});

// ===========================================================================
// 2. FakeMediaProbe (harness default) — a Voice upload gains duration_ms
// ===========================================================================

it('enriches an audio upload with meta.duration_ms under the FakeMediaProbe', function (): void {
    // The shared TestCase already registers FakeMediaProbe for Voice — assert it.
    expect(app(MediaProbe::class)->probe(probeAudioFile(), MediaKind::Voice, new MediaProbeResult)->facts['duration_ms'])->toBe(FakeMediaProbe::DURATION_MS);

    $channel = probeChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    probeUpload($channel, probeAudioFile(), '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertCreated()
        // WAV bytes → MediaKind::Voice, so the fake fills the canned duration_ms.
        ->assertJsonPath('data.type', MediaKind::Voice->value)
        ->assertJsonPath('data.meta.duration_ms', FakeMediaProbe::DURATION_MS);
});

it('surfaces the probed duration_ms through the AttachmentResource meta shape', function (): void {
    $channel = probeChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $meta = probeUpload($channel, probeAudioFile(), '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertCreated()
        ->json('data.meta');

    // Exact meta shape: the canned duration PLUS the slice-2a waveform envelope
    // (peaks + version) — no extra keys, nothing missing. Strengthened, not weakened,
    // over slice-1's duration-only assertion.
    expect($meta)->toBe([
        'duration_ms' => FakeMediaProbe::DURATION_MS,
        'waveform_peaks' => FakeMediaProbe::WAVEFORM_PEAKS,
        'waveform_version' => FakeMediaProbe::WAVEFORM_VERSION,
    ]);
});

// ===========================================================================
// 2a. slice-2a — a Voice upload gains the waveform peak envelope alongside
//     duration_ms, and it surfaces through AttachmentResource meta.
// ===========================================================================

it('enriches an audio upload with the waveform peak envelope under the FakeMediaProbe', function (): void {
    expect(app(MediaProbe::class)->probe(probeAudioFile(), MediaKind::Voice, new MediaProbeResult)->facts['duration_ms'])->toBe(FakeMediaProbe::DURATION_MS);

    $channel = probeChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    $response = probeUpload($channel, probeAudioFile(), '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertCreated()
        ->assertJsonPath('data.type', MediaKind::Voice->value)
        ->assertJsonPath('data.meta.duration_ms', FakeMediaProbe::DURATION_MS)
        ->assertJsonPath('data.meta.waveform_peaks', FakeMediaProbe::WAVEFORM_PEAKS)
        ->assertJsonPath('data.meta.waveform_version', FakeMediaProbe::WAVEFORM_VERSION);

    // The canned envelope is exactly 64 ints, each within 0..100 — the shape the
    // slice-2b renderer relies on. Assert that contract on what actually surfaced.
    $peaks = $response->json('data.meta.waveform_peaks');

    expect($peaks)->toBeArray()
        ->toHaveCount(64)
        ->and($peaks)->each->toBeInt();

    foreach ($peaks as $peak) {
        expect($peak)->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual(100);
    }

    expect($response->json('data.meta.waveform_version'))->toBe(1);
});

// ===========================================================================
// 3. non-audio uploads pass through untouched even with the fake bound
// ===========================================================================

it('leaves a non-audio upload meta untouched even under the FakeMediaProbe', function (callable $file, string $expectedType): void {
    expect(app(MediaProbe::class)->probe(probeAudioFile(), MediaKind::Voice, new MediaProbeResult)->facts['duration_ms'])->toBe(FakeMediaProbe::DURATION_MS);

    $channel = probeChannelWithMember('717982dd-6ff5-72fd-8e4c-2d9ceb205148');

    probeUpload($channel, $file(), '717982dd-6ff5-72fd-8e4c-2d9ceb205148')
        ->assertCreated()
        ->assertJsonPath('data.type', $expectedType)
        // the fake only enriches Voice — every other type keeps meta === [].
        ->assertJsonPath('data.meta', []);
})->with([
    'image/jpeg → image' => [fn () => UploadedFile::fake()->image('p.jpg'), 'image'],
    'application/pdf → document' => [fn () => UploadedFile::fake()->create('d.pdf', 8, 'application/pdf'), 'document'],
    'video label on non-video bytes → document' => [fn () => UploadedFile::fake()->create('clip.mp4', 8, 'video/mp4'), 'document'],
]);
