<?php

declare(strict_types=1);

namespace Acme\ChatomBadge\Tests;

use Acme\ChatomBadge\BadgeMediaServiceProvider;
use Acme\ChatomBadge\BadgeServiceProvider;
use Acme\ChatomBadge\Drivers\BadgeBroadcastDriver;
use Acme\ChatomBadge\Drivers\BadgeDriverFactory;
use Acme\ChatomBadge\Drivers\BadgePushDriver;
use Acme\ChatomBadge\Drivers\BadgeSearchDriver;
use Acme\ChatomBadge\Drivers\DeliveredFrame;
use Acme\ChatomBadge\Media\BadgeFileSource;
use Acme\ChatomBadge\Media\BadgeImageProbe;
use Acme\ChatomBadge\Media\BadgeImageRejected;
use Acme\ChatomBadge\Messages\BadgeContributor;
use Acme\ChatomBadge\Repair\BadgeAwardsRebuilder;
use Acme\ChatomBadge\Repair\BadgeProjection;
use Acme\ChatomBadge\Stages\BadgeRejection;
use Acme\ChatomBadge\Tests\Implementers\AcmeChannelNamer;
use Acme\ChatomBadge\Tests\Implementers\AcmeSpace;
use Acme\ChatomBadge\Tests\Implementers\AcmeTenantContext;
use Acme\ChatomBadge\Tests\Implementers\HeaderSpaceSelector;
use Acme\ChatomBadge\Tests\Support\BadgeActors;
use Chatom\Actors\Data\ActorRef;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\ChatManager;
use Chatom\ChatomServiceProvider;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SearchQuery;
use Chatom\Messages\Data\SendMessage;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Chatom\Storage\Contracts\MediaProbe;
use Chatom\Storage\Data\MediaProbeResult;
use Chatom\Storage\Enums\MediaKind;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use ReflectionClass;

/**
 * O2.2: every new or changed Implement contract of P2 has an implementation here that uses public types only and
 * names its parameters differently from the interface, so a named-argument call from core would fail. The example
 * replaces the built-in attachments module (BadgeMediaPlugin is the file provider; no module is installed), and core
 * drives each slot: message files and contributed fields, the image probe, the `acme` search/broadcast/push drivers
 * in two spaces, the host namer, tenant context and space selector, the rejection code on the wire and the scan.
 */
final class ImplementersTest extends PackageTestCase
{
    private const string OWNER = 'owner';

    private const string PLAIN = 'plain';

    private int $badges = 0;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, BadgeServiceProvider::class, BadgeMediaServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app['config'];
        $config->set('chatom.actors.providers', [BadgeActors::class]);
        $config->set('chatom.spaces', [AcmeSpace::class]);
        $config->set('chatom.drivers.search', 'acme');
        $config->set('chatom.drivers.broadcast', 'acme');
        $config->set('chatom.drivers.push', 'acme');
        $config->set('chatom.tenancy.context', AcmeTenantContext::class);
        $config->set('chatom.http.space_selector', HeaderSpaceSelector::class);
    }

    protected function tearDown(): void
    {
        AcmeTenantContext::$tenant = null;
        parent::tearDown();
    }

    public function test_implementations_rename_every_parameter_of_their_contract(): void
    {
        $implementers = [
            BadgeFileSource::class, BadgeImageProbe::class, BadgeDriverFactory::class, BadgeContributor::class,
            BadgeSearchDriver::class, BadgeBroadcastDriver::class, BadgePushDriver::class, BadgeAwardsRebuilder::class,
            AcmeChannelNamer::class, AcmeTenantContext::class, HeaderSpaceSelector::class,
        ];
        $checked = 0;

        foreach ($implementers as $implementer) {
            foreach ((new ReflectionClass($implementer))->getInterfaces() as $contract) {
                $spi = $contract->getAttributes(Spi::class)[0] ?? null;

                if ($spi === null || $spi->newInstance()->kind !== SpiKind::Implement) {
                    continue;
                }

                foreach ($contract->getMethods() as $method) {
                    $ours = (new ReflectionClass($implementer))->getMethod($method->getName())->getParameters();

                    foreach ($method->getParameters() as $position => $parameter) {
                        self::assertNotSame($parameter->getName(), $ours[$position]->getName(), "{$implementer}::{$method->getName()} keeps \${$parameter->getName()}");
                        $checked++;
                    }
                }
            }
        }

        self::assertGreaterThanOrEqual(30, $checked);
        self::assertInstanceOf(BadgeRejection::class, BadgeRejection::Empty);
    }

    public function test_core_hydrates_message_files_and_contributed_fields_from_the_example(): void
    {
        $channel = $this->channel();
        $message = $this->sendBadge($channel, 'Gold');

        $page = $this->withHeader('X-Badge-Actor', self::OWNER)->getJson('/api/v1/chatom/channels/'.$channel->value.'/messages')
            ->assertOk()->json('data');
        $view = collect($page)->firstWhere('id', $message);

        self::assertIsArray($view);
        self::assertSame(['Gold'], $view[BadgeContributor::FIELD]);
        self::assertSame([[
            'type' => 'image', 'url' => 'https://badges.acme.test/badge-1.svg', 'size_bytes' => 0, 'name' => 'Gold',
            'meta' => [], 'index' => 0,
        ]], $view['attachments']);
        $this->withHeader('X-Badge-Actor', self::OWNER)->getJson('/api/v1/chatom/messages/'.$message)
            ->assertOk()->assertJsonPath('data.'.BadgeContributor::FIELD, ['Gold'])->assertJsonPath('data.attachments.0.name', 'Gold');
    }

    public function test_badge_get_preserves_the_original_response_including_awarded_at(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 29)->setTime(12, 34, 56));

        foreach (['default', AcmeSpace::ID] as $spaceId) {
            $space = SpaceId::from($spaceId);
            $channel = $this->channel($space);
            $this->sendBadge($channel, 'Other', $space);
            $message = $this->app->make(Messages::class)->send(new SendMessage(
                channel: $channel,
                sender: ActorRef::of('badge_user', self::OWNER),
                content: MessageDocument::fromArray(['type' => 'doc', 'content' => [
                    ...$this->badgeDocument('Silver', 'badge-z')->toArray()['content'],
                    ...$this->badgeDocument('Gold', 'badge-a')->toArray()['content'],
                ]]),
                space: $space,
            ))->message->id->value;

            $this->withHeaders(['X-Badge-Actor' => self::OWNER, 'X-Acme-Space' => $spaceId === 'default' ? '' : $spaceId])
                ->getJson('/api/v1/chatom/badges/'.$message)->assertOk()->assertExactJson(['data' => [
                    ['message_id' => $message, 'instance_id' => 'badge-a', 'title' => 'Gold', 'awarded_at' => '2026-10-29 12:34:56'],
                    ['message_id' => $message, 'instance_id' => 'badge-z', 'title' => 'Silver', 'awarded_at' => '2026-10-29 12:34:56'],
                ]]);
        }
    }

    public function test_core_probe_dispatches_the_declared_kind_to_the_example_probe(): void
    {
        $probe = $this->app->make(MediaProbe::class);
        $image = UploadedFile::fake()->image('badge.png', 4, 3);

        $facts = $probe->probe($image, MediaKind::Image, new MediaProbeResult(['size_bytes' => 10]))->facts;

        self::assertSame(['size_bytes' => 10, 'width' => 4, 'height' => 3, 'acme_probe' => 'badge-image'], $facts);
        $this->expectException(BadgeImageRejected::class);
        $probe->probe(UploadedFile::fake()->createWithContent('badge.png', 'not an image'), MediaKind::Image, new MediaProbeResult);
    }

    public function test_driver_factory_builds_the_acme_search_driver_and_core_reads_its_ids(): void
    {
        $channel = $this->channel();
        $gold = $this->sendBadge($channel, 'Gold');
        $this->sendBadge($channel, 'Silver');
        $driver = $this->app->make(ChatManager::class)->searchDriver();

        self::assertInstanceOf(BadgeSearchDriver::class, $driver);
        $result = $driver->search(new SearchQuery(SpaceId::from('default'), $channel->value, 'Gol'));
        self::assertSame([$gold], $result->messageIds);
        self::assertNull($result->nextCursor);
        self::assertSame([], $driver->search(new SearchQuery(SpaceId::from(AcmeSpace::ID), $channel->value, 'Gol'))->messageIds);
        // Case-insensitive, and `%`/`_`/`!` are literal on every engine.
        $percent = $this->sendBadge($channel, '50% off');
        $underscore = $this->sendBadge($channel, 'file_name');
        self::assertSame([$gold], $driver->search(new SearchQuery(SpaceId::from('default'), $channel->value, 'gOLD'))->messageIds);
        self::assertSame([$percent], $driver->search(new SearchQuery(SpaceId::from('default'), $channel->value, '50%'))->messageIds);
        self::assertSame([$underscore], $driver->search(new SearchQuery(SpaceId::from('default'), $channel->value, 'e_n'))->messageIds);
        self::assertSame([], $driver->search(new SearchQuery(SpaceId::from('default'), $channel->value, '!'))->messageIds);
    }

    public function test_broadcast_and_push_reach_the_example_drivers_with_the_space_and_the_actor_type(): void
    {
        Event::fake([DeliveredFrame::class]);
        $default = $this->channel();
        $other = $this->channel(SpaceId::from(AcmeSpace::ID));
        $owner = ActorRef::of('badge_user', self::OWNER);

        // Typing and presence go to the presence name; member and message events reach the channel name through the
        // broadcasting adapter of the engine, on for every host with a broadcast driver.
        $this->app->make(Realtime::class)->startTyping(new StartTyping($default, $owner));
        $this->app->make(Realtime::class)->startTyping(new StartTyping($other, $owner, SpaceId::from(AcmeSpace::ID)));
        $this->app->make(Realtime::class)->heartbeat(new Heartbeat($owner));
        $this->sendBadge($default, 'Gold');
        $this->sendBadge($other, 'Gold', SpaceId::from(AcmeSpace::ID));

        $frames = $this->frames();
        $realtime = array_map(
            static fn (string $frame): string => explode(' #', $frame)[0],
            array_filter($frames, static fn (string $frame): bool => preg_match('/ #chatom\.(channel|member|message)\./', $frame) !== 1),
        );
        $namer = $this->app->make(ChannelNamer::class);
        $inDefault = 'broadcast '.$namer->presence(SpaceId::from('default'), $default->value);
        $inOther = 'broadcast '.$namer->presence(SpaceId::from(AcmeSpace::ID), $other->value);
        self::assertNotSame($namer->presence(SpaceId::from('default'), 'x'), $namer->presence(SpaceId::from(AcmeSpace::ID), 'x'));
        self::assertSame(2, count(array_keys($realtime, $inDefault, true)), 'typing + presence in the default space');
        self::assertSame(2, count(array_keys($realtime, $inOther, true)), 'typing + presence in the second space');
        self::assertSame(2, count(array_keys($realtime, 'push '.$namer->user(ActorRef::of('badge_user', self::PLAIN)), true)));
        self::assertContains('broadcast '.$namer->channel(SpaceId::from('default'), $default->value).' #chatom.message.created', $frames);
        self::assertContains('broadcast '.$namer->channel(SpaceId::from(AcmeSpace::ID), $other->value).' #chatom.message.created', $frames);
    }

    public function test_a_host_channel_namer_names_the_example_driver_channels(): void
    {
        $this->app->bind(ChannelNamer::class, AcmeChannelNamer::class);
        Event::fake([DeliveredFrame::class]);
        $other = $this->channel(SpaceId::from(AcmeSpace::ID));

        $this->app->make(Realtime::class)->startTyping(new StartTyping($other, ActorRef::of('badge_user', self::OWNER), SpaceId::from(AcmeSpace::ID)));
        $this->sendBadge($other, 'Gold', SpaceId::from(AcmeSpace::ID));

        self::assertSame([
            'broadcast acme-rt.acme_two.'.$other->value.' #chatom.channel.created',
            'broadcast acme-rt.acme_two.'.$other->value.' #chatom.member.added',
            'broadcast acme-rt.acme_two.'.$other->value.' #chatom.member.added',
            'broadcast acme-rt-presence.acme_two.'.$other->value.' #chatom.typing.started',
            'broadcast acme-rt.acme_two.'.$other->value.' #chatom.message.created',
            'push acme-rt-user.badge_user.plain #push',
        ], $this->frames());
    }

    public function test_the_host_tenant_context_prefixes_the_realtime_channels(): void
    {
        AcmeTenantContext::$tenant = 'tenant a';
        Event::fake([DeliveredFrame::class]);
        $channel = $this->channel();

        $this->app->make(Realtime::class)->startTyping(new StartTyping($channel, ActorRef::of('badge_user', self::OWNER)));
        $this->sendBadge($channel, 'Gold');

        $tenant = 'chatom.tenant.'.TenantKey::from('tenant a')->segment().'.';
        self::assertSame([
            'broadcast '.$tenant.'chatom.channel.'.$channel->value.' #chatom.channel.created',
            'broadcast '.$tenant.'chatom.channel.'.$channel->value.' #chatom.member.added',
            'broadcast '.$tenant.'chatom.channel.'.$channel->value.' #chatom.member.added',
            'broadcast '.$tenant.'chatom.channel.'.$channel->value.' #chatom.typing.started',
            'broadcast '.$tenant.'chatom.channel.'.$channel->value.' #chatom.message.created',
            'push '.$tenant.'chatom.user.badge_user:plain #push',
        ], $this->frames());
    }

    public function test_the_host_space_selector_picks_the_space_of_a_request_without_fallback(): void
    {
        $other = $this->channel(SpaceId::from(AcmeSpace::ID));
        $message = $this->sendBadge($other, 'Gold', SpaceId::from(AcmeSpace::ID));
        $uri = '/api/v1/chatom/channels/'.$other->value.'/messages';

        $page = $this->withHeaders(['X-Badge-Actor' => self::OWNER, 'X-Acme-Space' => AcmeSpace::ID])->getJson($uri)->assertOk()->json('data');
        self::assertSame([$message], array_column($page, 'id'));
        $this->withHeaders(['X-Badge-Actor' => self::OWNER, 'X-Acme-Space' => ''])->getJson($uri)->assertNotFound();
        self::assertGreaterThanOrEqual(400, $this->withHeaders(['X-Badge-Actor' => self::OWNER, 'X-Acme-Space' => 'nowhere'])->getJson($uri)->status());
    }

    public function test_the_example_rejection_code_reaches_the_wire(): void
    {
        $channel = $this->channel();
        // TrimStrings would blank the title before the codec sees it; the stage, not the codec, must reject it here.
        $this->withoutMiddleware(TrimStrings::class);

        $response = $this->withHeader('X-Badge-Actor', self::OWNER)->postJson('/api/v1/chatom/channels/'.$channel->value.'/messages', [
            'content' => $this->badgeDocument('   ')->toArray(),
        ]);

        $response->assertStatus(422)->assertJsonPath('code', 'message_rejected')->assertJsonPath('reason', BadgeRejection::Empty->value);
    }

    public function test_repair_scan_pages_the_example_projection_without_writes_then_applies_the_digest(): void
    {
        $channel = $this->channel();
        $first = $this->sendBadge($channel, 'Gold');
        $second = $this->sendBadge($channel, 'Silver');
        $space = $this->app->make(SpaceDefinitions::class)->default();
        $awards = $this->app['db']->connection($space->connectionName())->table($space->table('badge_award_projection'));
        (clone $awards)->insert(['message_id' => $second, 'instance_id' => 'badge-blank', 'title' => ' ']);
        $before = (clone $awards)->count();
        $ids = [$first, $second];
        sort($ids);

        $page = $this->scan(['--limit' => 1]);
        self::assertSame([$ids[0]], $page['ids']);
        $next = $this->scan(['--limit' => 1, '--cursor' => $page['extra']['scan']['next_cursor']]);
        self::assertSame([$ids[1]], $next['ids']);
        self::assertNull($next['extra']['scan']['next_cursor']);
        self::assertSame($before, (clone $awards)->count());

        self::assertSame(1, Artisan::call('chatom:repair', ['projection' => BadgeProjection::Awards->value, '--scan' => true, '--cursor' => 'not-a-cursor']));
        self::assertStringContainsString('invalid_cursor', Artisan::output());

        $all = $this->scan([]);
        self::assertSame(1, $all['drifted']);
        $this->artisan('chatom:repair', [
            'projection' => BadgeProjection::Awards->value, '--id' => $all['ids'], '--digest' => $all['digest'], '--apply' => true,
        ])->assertSuccessful();
        self::assertSame($before - 1, (clone $awards)->count());
        self::assertSame(0, $this->scan([])['drifted']);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{ids: list<string>, drifted: int, digest: string, extra: array{scan: array{next_cursor: ?string}}}
     */
    private function scan(array $options): array
    {
        self::assertSame(0, Artisan::call('chatom:repair', ['projection' => BadgeProjection::Awards->value, '--scan' => true, '--json' => true, ...$options]));

        return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> "<transport> <channel> #<event>" of every frame the acme drivers delivered */
    private function frames(): array
    {
        return Event::dispatched(DeliveredFrame::class)
            ->map(static fn (array $call): string => $call[0]->transport.' '.$call[0]->channel.' #'.$call[0]->event)->values()->all();
    }

    private function channel(?SpaceId $space = null): ChannelId
    {
        $owner = ActorRef::of('badge_user', self::OWNER);
        $channel = $this->app->make(Channels::class)->create(new CreateChannel(type: 'messaging', createdBy: $owner, space: $space));
        $this->app->make(Members::class)->add(new AddMember($channel->id, ActorRef::of('badge_user', self::PLAIN), actor: $owner, space: $space));

        return $channel->id;
    }

    private function sendBadge(ChannelId $channel, string $title, ?SpaceId $space = null): string
    {
        $this->badges++;

        return $this->app->make(Messages::class)->send(new SendMessage(
            channel: $channel,
            sender: ActorRef::of('badge_user', self::OWNER),
            content: $this->badgeDocument($title, 'badge-'.$this->badges),
            space: $space,
        ))->message->id->value;
    }

    private function badgeDocument(string $title, string $instance = 'badge-1'): MessageDocument
    {
        return MessageDocument::fromArray(['type' => 'doc', 'content' => [[
            'type' => 'paragraph', 'content' => [[
                'type' => 'extension', 'attrs' => ['ext' => 'acme.badge', 'instanceId' => $instance, 'version' => 2,
                    'data' => ['title' => $title], 'fallbackText' => '['.$title.' badge]'],
            ]],
        ]]]);
    }
}
