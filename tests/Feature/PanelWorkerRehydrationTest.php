<?php

declare(strict_types=1);

use Chatom\Chatom;
use Chatom\Contracts\Channels\ChannelRepository;
use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Chatom\Enums\Members\MemberRole;
use Chatom\Exceptions\Channels\ChannelNotFoundException;
use Chatom\Exceptions\Configuration\StaleScopeException;
use Chatom\Exceptions\NotAMemberException;
use Chatom\Exceptions\Panels\UnknownPanelException;
use Chatom\Http\Middleware\ResolveChatomUser;
use Chatom\Jobs\ReauthorizeScopedWork;
use Chatom\Models\Attachments\Attachment;
use Chatom\Models\Channels\Channel;
use Chatom\Models\Concerns\HasChatomPanel;
use Chatom\Models\Members\ChannelMember;
use Chatom\Models\Messages\Message;
use Chatom\Panels\Panel;
use Chatom\Panels\PanelRegistry;
use Chatom\Policies\Panels\PanelPolicyResolver;
use Chatom\Schema\PanelTablesBuilder;
use Chatom\Support\RestoredScope;
use Chatom\Support\ScopeIdentity;
use Chatom\Support\ScopeRehydrator;
use Chatom\Support\ScopeResolver;
use Chatom\Tests\Support\Database\IsolatedPanelDatabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

afterEach(function (): void {
    IsolatedPanelDatabase::tearDown();
});

function scopeWorkActor(string|int $id): Chatable
{
    return new class($id) implements Chatable
    {
        public function __construct(private readonly string|int $id) {}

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
    $resolver = new class implements UserResolver
    {
        public function resolveFromRequest(Request $request): ?Chatable
        {
            $id = $request->header('X-Chatom-Actor');

            return $id === null || $id === '' ? null : scopeWorkActor($id);
        }

        public function resolveById(string|int $id): ?Chatable
        {
            if ((string) $id === 'missing-actor') {
                return null;
            }

            return scopeWorkActor($id);
        }
    };

    config()->set('chatom.user.resolver', $resolver::class);
    app()->instance($resolver::class, $resolver);
});

function scopeWorkRun(array $payload): RestoredScope
{
    return (new ReauthorizeScopedWork($payload))->handle(
        app(ScopeRehydrator::class),
        app(ChannelRepository::class),
        app(PanelPolicyResolver::class),
    );
}

function scopeWorkDefaultChannel(string|int $actorId): Channel
{
    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => (string) $actorId,
    ]);

    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $actorId,
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

it('rehydrates serialized scope from ids and the definition digest', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeWorkDefaultChannel($actorId);
    $scopes = app(ScopeResolver::class);
    $identity = $scopes->identity(
        panelId: 'default',
        actorId: $actorId,
        channelId: (string) $channel->getKey(),
    );

    $restored = app(ScopeRehydrator::class)->restore($identity);

    expect($restored->identity->panelId)->toBe('default')
        ->and($restored->identity->actorId)->toBe($actorId)
        ->and($restored->identity->definitionDigest)->toBe($scopes->digest())
        ->and($restored->panel->getId())->toBe('default')
        ->and((string) $restored->actor->getChatomId())->toBe($actorId);
});

it('fails closed when the serialized digest does not match', function (): void {
    $payload = app(ScopeResolver::class)->identity(
        panelId: 'default',
        actorId: 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
    )->toArray();
    $payload['definition_digest'] = 'deadbeef';

    expect(fn () => app(ScopeRehydrator::class)->restoreFromArray($payload))
        ->toThrow(StaleScopeException::class, 'Serialized chatom scope does not match the compiled definition digest.');
});

it('fails closed when serialized scope is missing required fields', function (): void {
    expect(fn () => ScopeIdentity::fromArray([]))
        ->toThrow(StaleScopeException::class);
});

it('fails closed when the serialized actor cannot be resolved', function (): void {
    $identity = app(ScopeResolver::class)->identity(
        panelId: 'default',
        actorId: 'missing-actor',
    );

    expect(fn () => app(ScopeRehydrator::class)->restore($identity))
        ->toThrow(StaleScopeException::class, 'Unknown chatom actor [missing-actor].');
});

it('re-authorizes a job against the reloaded channel', function (): void {
    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channel = scopeWorkDefaultChannel($actorId);
    $identity = app(ScopeResolver::class)->identity(
        panelId: 'default',
        actorId: $actorId,
        channelId: (string) $channel->getKey(),
    );

    $restored = scopeWorkRun($identity->toArray());

    expect($restored->identity->channelId)->toBe((string) $channel->getKey())
        ->and((string) $restored->actor->getChatomId())->toBe($actorId);
});

it('403s a job whose reloaded actor is not a member', function (): void {
    $owner = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $outsider = 'cccccccc-cccc-7ccc-cccc-cccccccccccc';
    $channel = scopeWorkDefaultChannel($owner);
    $identity = app(ScopeResolver::class)->identity(
        panelId: 'default',
        actorId: $outsider,
        channelId: (string) $channel->getKey(),
    );

    expect(fn () => scopeWorkRun($identity->toArray()))
        ->toThrow(NotAMemberException::class);
});

it('does not keep a prior actor from leftover request state', function (): void {
    $first = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $second = 'cccccccc-cccc-7ccc-cccc-cccccccccccc';
    request()->attributes->set(ResolveChatomUser::ATTRIBUTE, scopeWorkActor($first));

    $restored = app(ScopeRehydrator::class)->restore(
        app(ScopeResolver::class)->identity(panelId: 'default', actorId: $second),
    );

    expect((string) $restored->actor->getChatomId())->toBe($second)
        ->and((string) request()->attributes->get(ResolveChatomUser::ATTRIBUTE)->getChatomId())->toBe($first);
});

it('fails closed when a queued payload names an unknown panel', function (): void {
    $payload = app(ScopeResolver::class)->identity(
        panelId: 'default',
        actorId: 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa',
    )->toArray();
    $payload['panel_id'] = 'ghost';

    expect(fn () => scopeWorkRun($payload))
        ->toThrow(UnknownPanelException::class);
});

it('404s a job that carries an overlapping id for the wrong panel', function (): void {
    IsolatedPanelDatabase::register('work_alpha');
    IsolatedPanelDatabase::register('work_beta');

    $alpha = (new Panel)
        ->id('alpha')
        ->connection('work_alpha')
        ->channelType('messaging')
        ->models([
            'channel' => ScopeWorkAlphaChannel::class,
            'member' => ScopeWorkAlphaMember::class,
            'message' => ScopeWorkAlphaMessage::class,
            'attachment' => ScopeWorkAlphaAttachment::class,
        ]);
    $beta = (new Panel)
        ->id('beta')
        ->connection('work_beta')
        ->channelType('messaging')
        ->models([
            'channel' => ScopeWorkBetaChannel::class,
            'member' => ScopeWorkBetaMember::class,
            'message' => ScopeWorkBetaMessage::class,
            'attachment' => ScopeWorkBetaAttachment::class,
        ]);

    $registry = new PanelRegistry;
    $registry->register((new Panel)->id('default')->channelType('messaging'));
    $registry->register($alpha);
    $registry->register($beta);
    app()->instance(PanelRegistry::class, $registry);
    app()->forgetInstance(Chatom::class);

    (new PanelTablesBuilder)->createAll($alpha);
    (new PanelTablesBuilder)->createAll($beta);

    $actorId = 'aaaaaaaa-aaaa-7aaa-aaaa-aaaaaaaaaaaa';
    $channelId = 'bbbbbbbb-bbbb-7bbb-bbbb-bbbbbbbbbbbb';

    ScopeWorkAlphaChannel::query()->create([
        'id' => $channelId,
        'type' => 'messaging',
        'created_by' => $actorId,
    ]);
    ScopeWorkAlphaMember::query()->create([
        'channel_id' => $channelId,
        'user_id' => $actorId,
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $identity = app(ScopeResolver::class)->identity(
        panelId: 'beta',
        actorId: $actorId,
        channelId: $channelId,
    );

    expect(fn () => scopeWorkRun($identity->toArray()))
        ->toThrow(ChannelNotFoundException::class, "Unknown chatom channel [{$channelId}].");
});

class ScopeWorkAlphaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'channels';
}

class ScopeWorkAlphaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'members';
}

class ScopeWorkAlphaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'messages';
}

class ScopeWorkAlphaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'alpha';

    protected string $chatomEntity = 'attachments';
}

class ScopeWorkBetaChannel extends Channel
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'channels';
}

class ScopeWorkBetaMember extends ChannelMember
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'members';
}

class ScopeWorkBetaMessage extends Message
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'messages';
}

class ScopeWorkBetaAttachment extends Attachment
{
    use HasChatomPanel;

    protected string $chatomPanel = 'beta';

    protected string $chatomEntity = 'attachments';
}
