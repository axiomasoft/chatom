<?php

declare(strict_types=1);

use AgenTools\Chatom\Contracts\RevisionedOwnerVisibility;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptProjector;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Spaces\Data\SpaceId;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/ContractDoubles.php';

pest()->group('database-free');

it('preserves the space name and stops after one empty snapshot batch', function (string $space): void {
    $messages = $this->createMock(MessageSnapshotReader::class);
    $messages->expects($this->once())->method('findMany')
        ->with(SpaceId::from($space), [MessageId::from('m1')])->willReturn([]);
    $owner = $this->createMock(RevisionedOwnerVisibility::class);
    $owner->expects($this->never())->method('revisions');
    $sources = new SourceAccess($this->createStub(ChannelAccess::class), $this->createStub(ViewerMessageReader::class), $owner);
    $projection = new TranscriptProjector($messages, $sources);

    expect($projection->projectForViewer('viewer', [
        ['space' => $space, 'actorType' => 'user', 'messageId' => 'm1', 'instanceId' => 'first'],
        ['space' => $space, 'actorType' => 'user', 'messageId' => 'm1', 'instanceId' => 'second'],
    ]))->toBe([]);
})->with(['42', 'default']);

it('keeps same-id messages from different channels in separate visibility batches', function (): void {
    $one = SourceReference::fromArray(['owner' => 'chatom', 'id' => 'shared', 'channel_id' => 'one']);
    $two = SourceReference::fromArray(['owner' => 'chatom', 'id' => 'shared', 'channel_id' => 'two']);
    $channels = $this->createMock(ChannelAccess::class);
    $channels->expects($this->exactly(2))->method('view')->willReturn(true);
    $messages = $this->createMock(ViewerMessageReader::class);
    $messages->expects($this->exactly(2))->method('visibilityOf')
        ->willReturnCallback(static function (SpaceId $space, ActorRef $viewer, array $references): array {
            expect(array_is_list($references))->toBeTrue()
                ->and($references)->toHaveCount(1);

            return ['shared' => $references[0]->channel->value === 'one' ? MessageReadVisibility::Visible : MessageReadVisibility::Missing];
        });
    $sources = new SourceAccess($channels, $messages, $this->createStub(RevisionedOwnerVisibility::class));

    expect($sources->visible(SpaceId::from('default'), ActorRef::of('user', 'viewer'), [$one, clone $one, $two]))
        ->toBe([$one->key() => true, $two->key() => false]);
});

it('keeps reference keys intact across the 200-message reader boundary', function (): void {
    $references = [];
    $expected = [];
    foreach (range(1, 201) as $id) {
        $reference = SourceReference::fromArray(['owner' => 'chatom', 'id' => (string) $id, 'channel_id' => 'channel']);
        $references[] = $reference;
        $expected[$reference->key()] = $id === 201;
    }
    $channels = $this->createMock(ChannelAccess::class);
    $channels->expects($this->once())->method('view')->willReturn(true);
    $messages = $this->createMock(ViewerMessageReader::class);
    $messages->expects($this->exactly(2))->method('visibilityOf')->willReturn([], ['201' => MessageReadVisibility::Visible]);
    $sources = new SourceAccess($channels, $messages, $this->createStub(RevisionedOwnerVisibility::class));

    expect($sources->visible(SpaceId::from('default'), ActorRef::of('user', 'viewer'), $references))->toBe($expected);
});

it('requests revisions once per distinct external reference and skips native-only batches', function (): void {
    $native = SourceReference::fromArray(['owner' => 'chatom', 'id' => 'm1', 'channel_id' => 'channel']);
    $external = SourceReference::fromArray(['owner' => 'files', 'id' => 'f1']);
    $space = SpaceId::from('default');
    $viewer = ActorRef::of('user', 'viewer');
    $owner = $this->createMock(RevisionedOwnerVisibility::class);
    $owner->expects($this->once())->method('revisions')
        ->with($space, $viewer, [$external])->willReturn([$external->key() => 5]);
    $sources = new SourceAccess($this->createStub(ChannelAccess::class), $this->createStub(ViewerMessageReader::class), $owner);

    expect($sources->externalRevisions($space, $viewer, [$native]))->toBe([])
        ->and($sources->externalRevisions($space, $viewer, [$native, $external, clone $external]))->toBe([$external->key() => 5]);
});
