<?php

declare(strict_types=1);

use Chatom\Attachments\AttachmentsPlugin;
use Chatom\Channels\ChannelTypeRegistry;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Internal\Services\DefinitionsLoader;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Diagnostics\Enums\Severity;
use Chatom\Forum\Exceptions\ForumSpaceMisconfiguredException;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Forum\Internal\Console\RerankTopicsCommand;
use Chatom\Forum\Internal\ForumContextHealthCheck;
use Chatom\Forum\Internal\Repair\ForumRankRebuilder;
use Chatom\Forum\Internal\Repair\ForumSearchRebuilder;
use Chatom\Forum\Internal\Repair\ForumVoteRebuilder;
use Chatom\Forum\Internal\Schema\ForumSchemaComponent;
use Chatom\Forum\Tests\Support\ForumContextPeerSpace;
use Chatom\Forum\Topics\Enums\ForumAction;
use Chatom\Members\Enums\MemberRole;
use Chatom\Plugins\Plugins;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Illuminate\Support\Facades\Artisan;

/**
 * chatom.forum is a plugin: every contribution lands in the compiled plugin graph, the provider keeps
 * only Laravel resources of its own config key, and the forum -> attachments edge is declared by the manifest.
 */
it('registers the forum plugin and compiles every contribution into the graph', function (): void {
    $graph = app(RuntimeDefinitions::class)->plugins;

    expect(Plugins::registered(app()))->toContain(ForumPlugin::class)
        ->and($graph->order)->toContain(ForumPlugin::ID)
        ->and($graph->resourceRoot(ForumPlugin::ID))->toBe(dirname(__DIR__, 6).'/packages/forum/resources')
        ->and(array_search(AttachmentsPlugin::ID, $graph->order, true))->toBeLessThan(array_search(ForumPlugin::ID, $graph->order, true))
        ->and($graph->sections)->toContain(...ForumPlugin::CONFIG_SECTIONS)
        ->and($graph->schemaComponents)->toContain(ForumSchemaComponent::class)
        ->and($graph->channelTypes[ForumPlugin::TYPE])->toEqual(ForumPlugin::channelType())
        ->and($graph->spaces)->toContain(ForumSpaceProvider::class)
        ->and($graph->rebuilders)->toContain(ForumVoteRebuilder::class, ForumRankRebuilder::class, ForumSearchRebuilder::class)
        ->and($graph->commands)->toContain(RerankTopicsCommand::class)
        ->and($graph->healthChecks)->toContain(ForumContextHealthCheck::class)
        ->and(array_values(array_filter($graph->routeGroups, static fn ($group): bool => $group->id === 'chatom.forum.api' && $group->owner === ForumPlugin::ID)))->toHaveCount(1)
        ->and($graph->stageOwners['forum.content-limits'])->toBe(ForumPlugin::ID)
        ->and($graph->stageOwners['forum.mark-rerank'])->toBe(ForumPlugin::ID)
        ->and($graph->stageOwners['forum.project-search'])->toBe(ForumPlugin::ID);
});

it('serves the forum routes under the core group and the rerank command from the plugin graph', function (): void {
    expect(route('chatom.forum.topics.store'))->toEndWith('/forum/topics')
        ->and(route('chatom.forum.messages.vote', ['id' => 'x']))->toContain('/forum/messages/x/vote')
        ->and(array_keys(Artisan::all()))->toContain('chatom:forum:rerank');
});

it('lists the ten forum operations with an Authorize stage in chatom:pipelines', function (): void {
    Artisan::call('chatom:pipelines');
    $output = Artisan::output();

    foreach ([
        'forum.accept-answer', 'forum.cast-vote', 'forum.create-topic', 'forum.delete-subscription', 'forum.flag-post',
        'forum.hide-post', 'forum.mark-read', 'forum.resolve-flag', 'forum.restore-post', 'forum.set-subscription',
    ] as $operation) {
        expect($output)->toMatch('/^'.preg_quote($operation, '/').'\s+authorize\s+forum\.authorize-/m');
    }
});

it('keeps the provider on Laravel resources and declares nothing through the legacy seams', function (): void {
    $source = (string) file_get_contents(dirname(__DIR__, 6).'/packages/forum/src/ForumServiceProvider.php');

    expect($source)->not->toContain('Legacy'.'Registration')
        ->and($source)->not->toContain('->tag(')
        ->and($source)->not->toContain('loadRoutesFrom')
        ->and($source)->not->toContain('->commands(')
        ->and($source)->not->toContain('->booted(')
        ->and(ForumServiceProvider::TYPE)->toBe(ForumPlugin::TYPE);
});

it('names no other plugin: disabling attachments leaves the forum graph valid', function (): void {
    $definitions = app(DefinitionsLoader::class)->compileWith(['chatom.plugins.disabled' => [AttachmentsPlugin::ID]]);

    expect($definitions->plugins->order)->toContain(ForumPlugin::ID)
        ->and($definitions->plugins->order)->not->toContain(AttachmentsPlugin::ID);
    $excluded = ! in_array(AttachmentsPlugin::ID, $definitions->plugins->order, true);
    ConformanceProofControl::verify('tests/Integration/Composition/Packages/forum/Feature/ForumPluginTest.php::names no other plugin: disabling attachments leaves the forum graph valid', 'forum-plugin-independence/v1', [
        'order' => $definitions->plugins->order, 'forum_present' => in_array(ForumPlugin::ID, $definitions->plugins->order, true),
        'attachments_present' => ! $excluded,
        'outcome' => $excluded ? 'rejected' : 'accepted', 'diagnostic' => $excluded ? AttachmentsPlugin::ID.' disabled' : '',
    ]);
});

it('does not hide the forum channel type behind the host config and lets a host override win', function (): void {
    expect(config('chatom.channel_types'))->not->toHaveKey(ForumPlugin::TYPE)
        ->and(app(ChannelTypeRegistry::class)->get(ForumPlugin::TYPE)->slowModeSeconds)->toBe(5);

    ChatomConfig::set('chatom.channel_types', [ForumPlugin::TYPE => ['slow_mode_seconds' => 42]]);

    expect(app(ChannelTypeRegistry::class)->get(ForumPlugin::TYPE)->slowModeSeconds)->toBe(42);
});

it('lets a host grant forum actions in config and rejects an unknown action at compile time', function (): void {
    ChatomConfig::set('chatom.channel_types', [ForumPlugin::TYPE => ['grants' => ['guest' => [ForumAction::CreateTopic->value]]]]);

    expect(app(ChannelTypeRegistry::class)->get(ForumPlugin::TYPE)->allows(MemberRole::Guest, ForumAction::CreateTopic))->toBeTrue();

    ChatomConfig::set('chatom.channel_types', [ForumPlugin::TYPE => ['grants' => ['guest' => ['create_topics']]]]);

    try {
        expect(fn () => app(RuntimeDefinitions::class))
            ->toThrow(InvalidConfigurationException::class, 'Channel type [forum_topic] grants unknown action [create_topics] to role [guest].');
    } finally {
        ChatomConfig::set('chatom.channel_types', []);
    }
});

it('fails closed at compile time with FORUM_MULTIPLE_CONTEXTS when a second space claims the forum topic table', function (): void {
    $proofObservations = [];
    ChatomConfig::set('chatom.spaces', [ForumContextPeerSpace::class]);

    try {
        expect(ConformanceProofControl::observeException(fn () => app(RuntimeDefinitions::class), $proofObservations, 'attempt-1'))
            ->toThrow(ForumSpaceMisconfiguredException::class, 'FORUM_MULTIPLE_CONTEXTS');
    } finally {
        // The Testbench teardown compiles the definitions again: leave it a valid space set.
        ChatomConfig::set('chatom.spaces', []);
    }
    ConformanceProofControl::verifyExceptions('tests/Integration/Composition/Packages/forum/Feature/ForumPluginTest.php::fails closed at compile time with FORUM_MULTIPLE_CONTEXTS when a second space claims the forum topic table', 'owning-detector-exceptions/v1', $proofObservations, $this->dataName() === '' ? null : $this->dataName());
});

it('compiles when the peer space lives on another connection', function (): void {
    ForumContextPeerSpace::$connection = 'mysql';
    ChatomConfig::set('chatom.spaces', [ForumContextPeerSpace::class]);

    try {
        $definitions = app(RuntimeDefinitions::class);
        expect($definitions->spaces->has('board'))->toBeTrue();
        $spaces = array_keys($definitions->spaces->all());
    } finally {
        ForumContextPeerSpace::$connection = null;
    }
    ConformanceProofControl::verify('tests/Integration/Composition/Packages/forum/Feature/ForumPluginTest.php::compiles when the peer space lives on another connection', 'forum-plugin-peer-connection/v1', [
        'spaces' => $spaces, 'peer_present' => $definitions->spaces->has('board'),
        'outcome' => $definitions->spaces->has('board') ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('reports a clean forum.context doctor slice, and FORUM_MULTIPLE_CONTEXTS when a peer claims the topic table at runtime', function (): void {
    $check = app(ForumContextHealthCheck::class);
    $forum = app(SpaceDefinitions::class)->get(SpaceId::from('forum'));

    expect($check->code())->toBe('forum.context')
        ->and($check->slice($forum))->toBe([[], ['single_context' => true]]);

    $peer = (new ForumContextPeerSpace)->space(new Space);
    spaceRegistryFixture(app(SpaceRegistry::class), $peer);
    [$findings, $payload] = app(ForumContextHealthCheck::class)->slice($forum);

    expect($findings)->toHaveCount(1)
        ->and($findings[0])->toBeInstanceOf(DoctorFinding::class)
        ->and($findings[0]->code)->toBe('FORUM_MULTIPLE_CONTEXTS')
        ->and($findings[0]->severity)->toBe(Severity::Error)
        ->and($findings[0]->slice)->toBe('forum.context')
        ->and($payload)->toBe(['single_context' => false]);
});
