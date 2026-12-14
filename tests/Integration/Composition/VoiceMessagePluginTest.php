<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Attachments\Data\AttachmentData;
use Chatom\Attachments\Internal\Services\AttachmentsSignedUrlCheck;
use Chatom\Attachments\Testing\StagedAttachment;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Enums\NodeStorage;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Views\MessageViewMapper;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Storage\Enums\MediaKind;
use Chatom\VoiceMessage\Internal\FfprobeHealthCheck;
use Chatom\VoiceMessage\Internal\Probes\FfprobeMediaProbe;
use Chatom\VoiceMessage\Internal\Sections\VoiceProbeSection;
use Chatom\VoiceMessage\Internal\Sections\VoiceWaveformSection;
use Chatom\VoiceMessage\VoiceMessagePlugin;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

it('compiles the voice-message plugin: node, health check and the dependency on attachments', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect($graph->order)->toContain(AttachmentsPlugin::ID, VoiceMessagePlugin::ID)
        ->and(array_search(AttachmentsPlugin::ID, $graph->order, true))->toBeLessThan(array_search(VoiceMessagePlugin::ID, $graph->order, true))
        ->and($graph->mediaProbes)->toBe([MediaKind::Voice->value => FfprobeMediaProbe::class])
        ->and($graph->resourceRoot(VoiceMessagePlugin::ID))->toBe(dirname(__DIR__, 3).'/packages/voice-message/resources')
        ->and($graph->nodeOwners['chatom.voice-message'])->toBe(VoiceMessagePlugin::ID)
        ->and($graph->nodes['chatom.voice-message']->storage)->toBe(NodeStorage::External)
        ->and($graph->healthChecks)->toContain(FfprobeHealthCheck::class, AttachmentsSignedUrlCheck::class)
        ->and($graph->sections)->toContain(VoiceProbeSection::class, VoiceWaveformSection::class);
});

it('compiles with attachments disabled: voice-message requires no other plugin', function (): void {
    config(['chatom.plugins.disabled' => [AttachmentsPlugin::ID]]);

    $graph = app(DefinitionsLoader::class)->load()->plugins;

    expect($graph->order)->toContain(VoiceMessagePlugin::ID)->not->toContain(AttachmentsPlugin::ID)
        ->and($graph->mediaProbes)->toBe([MediaKind::Voice->value => FfprobeMediaProbe::class]);
});

it('reports a missing ffprobe through the voice-message.ffprobe health check', function (): void {
    $space = app(SpaceDefinitions::class)->default();
    [$findings, $facts] = (new FfprobeHealthCheck)->slice($space);

    expect((new FfprobeHealthCheck)->code())->toBe('voice-message.ffprobe')
        ->and($facts)->toHaveKey('ffprobe')
        ->and(count($findings))->toBe((int) ! $facts['ffprobe'] + (int) ! $facts['ffmpeg']);
});

it('checks executable health and reports best-effort ffmpeg separately', function (): void {
    $directory = sys_get_temp_dir().'/chatom-voice-health-'.bin2hex(random_bytes(8));
    mkdir($directory);
    file_put_contents($directory.'/ffprobe', "#!/bin/sh\nexit 1\n");
    chmod($directory.'/ffprobe', 0755);
    $original = getenv('PATH');
    putenv('PATH='.$directory);

    try {
        [$findings, $facts] = (new FfprobeHealthCheck)->slice(app(SpaceDefinitions::class)->default());
        expect($facts)->toBe(['ffprobe' => false, 'ffmpeg' => false])
            ->and(array_column($findings, 'code'))->toBe(['VOICE-FFPROBE-001', 'VOICE-FFMPEG-001'])
            ->and($findings[1]->message)->toContain('best-effort');
        file_put_contents($directory.'/ffprobe', "#!/bin/sh\nexit 0\n");
        [$findings, $facts] = (new FfprobeHealthCheck)->slice(app(SpaceDefinitions::class)->default());
        expect($facts)->toBe(['ffprobe' => true, 'ffmpeg' => false])
            ->and(array_column($findings, 'code'))->toBe(['VOICE-FFMPEG-001']);
    } finally {
        putenv('PATH='.$original);
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('reads a stored voice-message node as unknown once voice-message is disabled, while attachments keeps working', function (): void {
    $sender = new class implements Actor
    {
        public function getChatomId(): string|int
        {
            return '136304e6-b54e-b7f0-ba31-897fcb5d783a';
        }

        public function getChatomName(): string
        {
            return 'Voice sender';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => (string) $sender->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => $sender->getChatomId(),
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $sender,
        body: '',
        content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'extension', 'attrs' => [
            'ext' => 'chatom.voice-message', 'instanceId' => 'voice-1', 'version' => 1, 'fallbackText' => '[voice-message]', 'data' => ['attachmentIndex' => 0],
        ]]]]),
        contributions: ['attachments' => [StagedAttachment::forChannel(new AttachmentData(
            type: MediaKind::Voice, url: 'https://example.test/note.ogg', sizeBytes: 4096, name: 'note.ogg', meta: ['duration_ms' => 18342],
        ), $sender, ChannelId::from((string) $channel->getKey()))]],
    ));

    ChatomConfig::override(['chatom.plugins.disabled' => [VoiceMessagePlugin::ID]]);
    $graph = app(RuntimeDefinitions::class)->plugins;
    $view = app(MessageViewMapper::class)->map($message->fresh(), app(SpaceDefinitions::class)->default());
    $node = $view->nodes[0]->toArray();

    expect($graph->order)->toContain(AttachmentsPlugin::ID)->not->toContain(VoiceMessagePlugin::ID)
        ->and($graph->nodes)->not->toHaveKey('chatom.voice-message')
        ->and($graph->capability('attachments'))->not->toBeNull()
        ->and($node['type'])->toBe('chatom.voice-message')
        ->and($node['status'])->toBe('unknown')
        ->and($node['reason'])->toBe('unregistered')
        ->and($node['fallbackText'])->toBe('[voice-message]');
});
