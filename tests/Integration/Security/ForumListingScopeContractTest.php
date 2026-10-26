<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Contracts\ChannelListingPolicy;
use Chatom\Authorization\Policies\ChannelPolicy;
use Chatom\Channels\Contracts\ChannelListingScope;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\ChannelReference;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Composition\PublicListingPolicy;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function portOuterQuery(): Builder
{
    return DB::table(app(SpaceDefinitions::class)->default()->table('channels').' as owned');
}

it('adds only a correlated owner predicate and preserves caller selection order and limit', function (): void {
    $visible = PortRows::channel();
    $hidden = PortRows::channel();
    PortRows::seat($visible);
    PortRows::seat($hidden)->update(['left_at' => now()]);
    $query = portOuterQuery()->select('owned.id')->orderBy('owned.id')->limit(20);
    $before = [$query->from, $query->columns, $query->orders, $query->limit, $query->joins];
    app(ChannelListingScope::class)->constrain($query, SpaceId::from('default'), PortRows::viewer(), new ChannelReference('owned', 'id'));
    expect([$query->from, $query->columns, $query->orders, $query->limit, $query->joins])->toBe($before)
        ->and($query->pluck('owned.id')->all())->toBe([$visible->getKey()])
        ->and(strtolower($query->toSql()))->toContain('exists');
});

it('has both directions of list detail parity for public moderator and active-seat denial', function (): void {
    app()->bind(ChannelPolicy::class, PublicListingPolicy::class);
    $channels = [PortRows::channel('public'), PortRows::channel(), PortRows::channel('denied')];
    PortRows::seat($channels[2]);
    foreach (['reader', 'moderator'] as $actor) {
        $viewer = PortRows::viewer($actor);
        $query = portOuterQuery();
        app(ChannelListingScope::class)->constrain($query, SpaceId::from('default'), $viewer, new ChannelReference('owned', 'id'));
        $listed = $query->pluck('owned.id')->all();
        foreach ($channels as $channel) {
            expect(in_array($channel->getKey(), $listed, true))->toBe(app(ChannelAccess::class)->view(
                SpaceId::from('default'), ChannelId::from($channel->getKey()), $viewer));
        }
    }
});

it('fails closed before SQL when a view override has no listing adapter', function (): void {
    app()->bind(ChannelPolicy::class, fn () => new readonly class(app(Authorizer::class), app(ActorDirectory::class)) extends ChannelPolicy
    {
        public function view(Actor $actor, Channel $channel): bool
        {
            return true;
        }
    });
    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(fn () => app(ChannelListingScope::class)->constrain(portOuterQuery(), SpaceId::from('default'), PortRows::viewer(), new ChannelReference('owned', 'id')))
        ->toThrow(InvalidConfigurationException::class, 'CHANNEL_LISTING_POLICY_REQUIRED');
    expect(DB::getQueryLog())->toBe([]);
});

it('rejects host adapter layout mutation and SQL expressions in references', function (string $mutation): void {
    app()->instance(ChannelListingPolicy::class, new readonly class($mutation) implements ChannelListingPolicy
    {
        public function __construct(private string $mutation) {}

        public function constrain(Builder $coreChannelIds, SpaceId $space, ActorRef $viewer): void
        {
            match ($this->mutation) {
                'from' => $coreChannelIds->from('foreign'),
                'select' => $coreChannelIds->select('secret'),
                'join' => $coreChannelIds->join('foreign', 'foreign.id', '=', 'id'),
                'order' => $coreChannelIds->orderBy('id'),
                'bindings' => $coreChannelIds->setBindings(['secret'], 'select'),
                'callback' => $coreChannelIds->afterQuery(static fn ($rows) => $rows),
                default => $coreChannelIds->limit(1),
            };
        }
    });
    expect(fn () => app(ChannelListingScope::class)->constrain(portOuterQuery(), SpaceId::from('default'), PortRows::viewer(), new ChannelReference('owned', 'id')))
        ->toThrow(LogicException::class, 'LISTING_POLICY_QUERY_MUTATION')
        ->and(fn () => new ChannelReference('owned) OR 1=1 --'))->toThrow(InvalidArgumentException::class);
})->with(['from', 'select', 'join', 'order', 'limit', 'bindings', 'callback']);

it('rejects a caller query on a different connection object before SQL', function (): void {
    config(['database.connections.p2_foreign' => config('database.connections.'.DB::getDefaultConnection())]);
    $foreign = DB::connection('p2_foreign')->table('caller_owned as owned');
    expect(fn () => app(ChannelListingScope::class)->constrain($foreign, SpaceId::from('default'), PortRows::viewer(), new ChannelReference('owned')))
        ->toThrow(InvalidArgumentException::class, 'exact space connection');
    DB::purge('p2_foreign');
});
