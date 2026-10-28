<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Spaces\ChatSpaceProvider;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\Internal\Services\IsolatedSpaceDatabase;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Fixtures\Outbox\AcmeOutboxConsumer;
use Chatom\Tests\Fixtures\Outbox\WithAcmeOutbox;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaChannel;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMember;
use Chatom\Tests\Fixtures\Spaces\Bound\AlphaMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * P3.1: the outbox key follows the id strategy of the space. A bigint space keys its outbox by auto-increment, so a
 * send there stages its events instead of failing on a uuid written into an integer column; `event_id` stays the
 * identity of the event, and the relay completes an open intent of that space.
 */
uses(RefreshDatabase::class, WithAcmeOutbox::class);

const BSO_CONNECTION = 'bso_alpha';

final class BigintOutboxSpaceProvider extends ChatSpaceProvider
{
    public function space(Space $space): Space
    {
        return $space->id('alpha')->idStrategy('bigint')->tablePrefix('alpha_chat')->connection(BSO_CONNECTION)
            ->channelType('messaging')->features(['attachments' => false])
            ->models(['channel' => AlphaChannel::class, 'member' => AlphaMember::class, 'message' => AlphaMessage::class]);
    }
}

beforeEach(function (): void {
    $this->bootedSpaces = app(SpaceRegistry::class);
    AcmeOutboxConsumer::$consumed = [];
});

afterEach(function (): void {
    app()->instance(SpaceRegistry::class, $this->bootedSpaces);
    IsolatedSpaceDatabase::tearDown();
});

/** The bigint space "alpha" on its own connection, migrated, with channel 1 and the sender seated. */
function bsoSpace(): Space
{
    IsolatedSpaceDatabase::register(BSO_CONNECTION);

    ChatomConfig::set('chatom.spaces', [...config('chatom.spaces', []), BigintOutboxSpaceProvider::class]);
    $space = app(SpaceRegistry::class)->get('alpha');
    (new SchemaFixtures)->migrate($space);

    AlphaChannel::query()->create(['id' => 1, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 1]);
    AlphaMember::query()->create([
        'channel_id' => 1, 'actor_type' => 'user', 'actor_id' => 1,
        'channel_role' => MemberRole::Owner, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $space;
}

function bsoSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): int
        {
            return 1;
        }

        public function getChatomName(): string
        {
            return 'Sender';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

it('stages the events of a send in a bigint space under auto-increment outbox ids', function (): void {
    bsoSpace();

    $message = app(MessageService::class)->send(new SendMessageInput(channelId: '1', sender: bsoSender(), body: 'hello', space: 'alpha'));
    $rows = DB::connection(BSO_CONNECTION)->table('alpha_chat_outbox')->orderBy('id')->get();

    expect($message->getKey())->toBe(1)
        ->and($rows)->not->toBeEmpty()
        ->and($rows->pluck('space')->unique()->all())->toBe(['alpha']);

    foreach ($rows as $index => $row) {
        expect((int) $row->id)->toBe($index + 1)
            ->and($row->event_id)->toBeString()->not->toBe((string) $row->id);
    }

    expect($rows->pluck('status')->unique()->all())->toBe(['fanned'])
        ->and(AcmeOutboxConsumer::$consumed)->toBe($rows->map(fn (object $row): string => 'alpha:'.$row->event_id)->all());
});

it('lets the relay complete an open intent of a bigint space', function (): void {
    bsoSpace();
    app(MessageService::class)->send(new SendMessageInput(channelId: '1', sender: bsoSender(), body: 'hello', space: 'alpha'));
    $outbox = DB::connection(BSO_CONNECTION)->table('alpha_chat_outbox');
    $row = $outbox->clone()->orderBy('id')->first();
    $outbox->clone()->where('id', $row->id)->update(['status' => 'open', 'available_at' => now()->subSecond()]);
    AcmeOutboxConsumer::$consumed = [];

    $this->artisan('chatom:relay')->assertSuccessful();

    expect(AcmeOutboxConsumer::$consumed)->toBe(['alpha:'.$row->event_id])
        ->and($outbox->clone()->where('id', $row->id)->value('status'))->toBe('fanned')
        ->and($outbox->clone()->where('status', 'open')->count())->toBe(0);
});
