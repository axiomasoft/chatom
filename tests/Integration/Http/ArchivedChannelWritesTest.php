<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\UnarchiveChannel;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Pins\Data\PinMessage;
use Chatom\Pins\Data\UnpinMessage;
use Chatom\Reactions\Data\AddReaction;
use Chatom\Reactions\Data\ReactionSummary;
use Chatom\Reactions\Data\RemoveReaction;
use Chatom\Testkit\Internal\Actors\TestActor;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

const ARCHIVED_WRITES_OWNER = '5b0e7c1d-2a44-4f0e-8c61-000000000002';

final readonly class ArchivedWritesProvider implements ActorProvider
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
    ChatomConfig::set('chatom.actors.providers', [ArchivedWritesProvider::class]);
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

/** @return array{0: Chatom, 1: ActorRef, 2: MessageView} a pinned, reacted message whose channel is archived */
function archivedWritesMessage(): array
{
    $api = app(Chatom::class);
    $owner = ActorRef::of('user', ARCHIVED_WRITES_OWNER);
    $channel = $api->channels()->create(new CreateChannel(type: 'messaging', createdBy: $owner, name: 'archived-writes'));
    $message = $api->messages()->send(SendMessage::text($channel->id, $owner, 'before archive'))->message;
    $api->pins()->pin(new PinMessage($message->id, $owner));
    $api->reactions()->add(new AddReaction($message->id, $owner, '👍'));
    $current = $api->channels()->find(new FindChannel($channel->id));
    $api->channels()->archive(new ArchiveChannel($channel->id, $owner, $current->revision));

    return [$api, $owner, $api->messages()->find(new FindMessage($message->id))];
}

it('refuses edits, reactions and pins in an archived channel with channel_archived', function (): void {
    [$api, $owner, $message] = archivedWritesMessage();

    expect(fn () => $api->messages()->edit(new EditMessage($message->id, $owner, MessageDocument::fromPlainText('edited'), $message->revision)))
        ->toThrow(ChannelArchivedException::class)
        ->and(fn () => $api->reactions()->add(new AddReaction($message->id, $owner, '🎉')))->toThrow(ChannelArchivedException::class)
        ->and(fn () => $api->reactions()->remove(new RemoveReaction($message->id, $owner, '👍')))->toThrow(ChannelArchivedException::class)
        ->and(fn () => $api->pins()->unpin(new UnpinMessage($message->id, $owner)))->toThrow(ChannelArchivedException::class)
        ->and(fn () => $api->pins()->pin(new PinMessage($message->id, $owner)))->toThrow(ChannelArchivedException::class);

    $summary = $api->reactions()->summary(new ReactionSummary($message->id));
    expect($summary)->toHaveCount(1)->and($summary[0]->emoji)->toBe('👍');
});

it('answers REST edits, reactions and pins in an archived channel with 409', function (): void {
    [, , $message] = archivedWritesMessage();
    $headers = ['X-Chatom-Actor' => ARCHIVED_WRITES_OWNER];
    $id = $message->id->value;

    $this->postJson(route('chatom.reactions.store', ['message' => $id]), ['emoji' => '🎉'], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'channel_archived');
    $this->deleteJson(route('chatom.pins.destroy', ['message' => $id]), [], $headers)
        ->assertStatus(409)->assertJsonPath('code', 'channel_archived');
});

it('keeps message deletion open in an archived channel and reopens writes after unarchive', function (): void {
    [$api, $owner, $message] = archivedWritesMessage();

    $api->messages()->delete(new DeleteMessage($message->id, $owner, DeleteScope::Everyone, $message->revision));

    $channel = $api->channels()->find(new FindChannel($message->channel));
    $api->channels()->unarchive(new UnarchiveChannel($channel->id, $owner, $channel->revision));
    $fresh = $api->messages()->send(SendMessage::text($channel->id, $owner, 'open again'))->message;
    $api->reactions()->add(new AddReaction($fresh->id, $owner, '🎉'));

    expect($api->reactions()->summary(new ReactionSummary($fresh->id)))->toHaveCount(1);
});
