<?php

declare(strict_types=1);

use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Reads\SqlChannelSnapshots;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReferenceId;
use Chatom\Messages\Data\MessageStreamCursor;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Messages\Internal\Reads\ReadStorage;
use Chatom\Messages\Internal\Reads\SqlMessageSnapshots;
use Chatom\Messages\Internal\Reads\SqlStreamAggregates;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Illuminate\Container\Container;

pest()->group('database-free');

it('omits keys outside the space strategy without opening a connection', function (string $strategy, string $key): void {
    $id = SpaceId::from('default');
    $spaces = $this->createStub(SpaceDefinitions::class);
    $spaces->method('get')->willReturn(new Space(id: 'default', idStrategy: $strategy, tableMap: [
        'channels' => 'channels', 'messages' => 'messages',
    ]));
    $transactions = $this->createMock(SpaceTransactions::class);
    $transactions->expects($this->never())->method('connection');
    $storage = new ReadStorage($spaces, $transactions);
    $channels = new SqlChannelSnapshots($storage);
    $messages = new SqlMessageSnapshots($storage);

    expect($channels->find($id, ChannelId::from($key)))->toBeNull()
        ->and($channels->findMany($id, [ChannelId::from($key)]))->toBe([])
        ->and($messages->find($id, MessageId::from($key)))->toBeNull()
        ->and($messages->findMany($id, [MessageId::from($key)]))->toBe([]);
})->with([
    'leading zero' => ['bigint', '01'],
    'outside signed bigint' => ['bigint', '9223372036854775808'],
    'malformed UUID' => ['uuid7', 'not-a-uuid'],
    'noncanonical UUID' => ['uuid7', 'AAAAAAAA-AAAA-7AAA-8AAA-AAAAAAAAAAAA'],
    'noncanonical ULID' => ['ulid', '01arz3ndektsv4rrffq69g5fav'],
]);

it('treats noncanonical stream keys as absent before SQL while retaining lock checks', function (): void {
    $id = SpaceId::from('default');
    $spaces = $this->createStub(SpaceDefinitions::class);
    $spaces->method('get')->willReturn(new Space(id: 'default', idStrategy: 'bigint', tableMap: ['messages' => 'messages']));
    $transactions = $this->createMock(SpaceTransactions::class);
    $transactions->expects($this->never())->method('connection');
    $app = new Container;
    $stream = new SqlStreamAggregates(
        new ReadStorage($spaces, $transactions), $this->createStub(MessageReadLocks::class),
        new CompiledSchema([], [], []), new PluginContributions($app), $app,
    );
    $wrong = ChannelId::from('01');
    $channel = ChannelId::from('1');
    $message = MessageId::from('01');
    $ref = new MessageReferenceId($channel, $message);
    $cursor = new MessageStreamCursor($message, new DateTimeImmutable);

    expect(fn () => $stream->visibleIds($id, [$ref], MessageReadConsistency::CurrentLocked))->toThrow(LogicException::class)
        ->and(fn () => $stream->visibleIds($id, array_fill(0, 501, $ref)))->toThrow(InvalidArgumentException::class)
        ->and($stream->visibleIds($id, [$ref]))->toBe([])
        ->and($stream->counts($id, [$wrong]))->toBe(['01' => 0])
        ->and($stream->ordinal($id, $channel, $message))->toBeNull()
        ->and($stream->ordinal($id, $wrong, MessageId::from('1')))->toBeNull()
        ->and($stream->cursorAtOrdinal($id, $wrong, 1))->toBeNull()
        ->and($stream->countsAfterCursors($id, ['01' => null, '1' => $cursor]))->toBe(['01' => 0, '1' => 0]);
});

it('checks raw batch limits before discarding duplicates or missing ids', function (): void {
    $id = SpaceId::from('default');
    $spaces = $this->createMock(SpaceDefinitions::class);
    $spaces->expects($this->never())->method('get');
    $storage = new ReadStorage($spaces, $this->createStub(SpaceTransactions::class));

    expect(fn () => (new SqlChannelSnapshots($storage))->findMany($id, array_fill(0, 101, ChannelId::from('01'))))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new SqlMessageSnapshots($storage))->findMany($id, array_fill(0, 501, MessageId::from('01'))))
        ->toThrow(InvalidArgumentException::class);
});
