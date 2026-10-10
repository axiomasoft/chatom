<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelView;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\UnarchiveChannel;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

const ARCHIVED_SEND_OWNER = '5b0e7c1d-2a44-4f0e-8c61-000000000001';

final readonly class ArchivedSendProvider implements ActorProvider
{
    use ProvidesTestActorType;

    public function resolveById(string|int $id): Actor
    {
        return new TestActor((string) $id);
    }

    public function fromRequest(Request $request): ?Actor
    {
        $id = $request->header('X-Chatom-Actor');

        return is_string($id) && $id !== '' ? new TestActor($id) : null;
    }
}

beforeEach(function (): void {
    ChatomConfig::set('chatom.actors.providers', [ArchivedSendProvider::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/** @return array{0: Chatom, 1: ActorRef, 2: ChannelView} archived channel */
function archivedSendChannel(): array
{
    $api = app(Chatom::class);
    $owner = ActorRef::of('user', ARCHIVED_SEND_OWNER);
    $channel = $api->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'archived-send'));
    $archived = $api->channels()->archive(new ArchiveChannel($channel->id, $owner, $channel->revision));

    return [$api, $owner, $archived];
}

it('refuses a REST send to an archived channel with 409 channel_archived', function (): void {
    [, , $channel] = archivedSendChannel();

    $this->postJson(
        route('chatom.messages.store', ['channel' => $channel->id->value]),
        ['body' => 'into the archive'],
        ['X-Chatom-Actor' => ARCHIVED_SEND_OWNER],
    )->assertStatus(409)->assertJsonPath('code', 'channel_archived');

    expect(Message::query()->where('channel_id', $channel->id->value)->count())->toBe(0);
});

it('refuses a PHP API send to an archived channel and accepts it again after unarchive', function (): void {
    [$api, $owner, $channel] = archivedSendChannel();

    expect(fn () => $api->messages()->send(SendMessage::text($channel->id, $owner, 'blocked')))
        ->toThrow(ChannelArchivedException::class);

    $api->channels()->unarchive(new UnarchiveChannel($channel->id, $owner, $channel->revision));

    expect($api->messages()->send(SendMessage::text($channel->id, $owner, 'open again'))->message->channel->equals($channel->id))->toBeTrue();
});

it('applies the archive to a replay like any current authorization check', function (): void {
    $api = app(Chatom::class);
    $owner = ActorRef::of('user', ARCHIVED_SEND_OWNER);
    $channel = $api->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'archived-replay'));
    $send = SendMessage::text($channel->id, $owner, 'before archive')->withClientMessageId('archived-replay-1');
    $first = $api->messages()->send($send);
    expect($first->receipt)->toBe(ReceiptCode::Created);
    $current = $api->channels()->find(new FindChannel($channel->id));
    $api->channels()->archive(new ArchiveChannel($channel->id, $owner, $current->revision));

    expect(fn () => $api->messages()->send($send))->toThrow(ChannelArchivedException::class);
});
