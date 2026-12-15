<?php

declare(strict_types=1);

use AgenTools\Chatom\AssistantProvider;
use AgenTools\Chatom\Contracts\AssistantDirectory;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\ResponseAuthority;
use AgenTools\Chatom\Data\ResponseBinding;
use AgenTools\Chatom\Data\ResponseIdentity;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Nodes\ArtifactCodec;
use AgenTools\Chatom\Nodes\ReferenceV1ToV2;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptNodes;
use AgenTools\Chatom\TranscriptPlugin;
use AgenTools\Chatom\TranscriptProjector;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenTools\Chatom\UnavailableOwners;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\EditMessage;
use Chatom\Messages\Data\FindMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Notifications\Contracts\PushDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Notifications\Internal\WakePushRelay;
use Chatom\Operations\Enums\ReceiptCode;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Outbox\Internal\DeliveryRelay;
use Chatom\Plugins\Plugins;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\UnreadCount;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Testkit\DriverTesting;
use Chatom\Tests\Fixtures\AgenToolsChatom\HumanProvider;
use Chatom\Tests\Fixtures\AgenToolsChatom\OwnerContractsDouble;
use Chatom\Tests\Fixtures\Spaces\ThreadedDefaultSpace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Fixtures/AgenToolsChatom/ContractDoubles.php';
pest()->group('committed-baseline');

const I2_HUMAN = '00000000-0000-4000-8000-000000000001';

beforeEach(function (): void {
    app()->instance('chatom.plugins', [...Plugins::registered(app()), TranscriptPlugin::class]);
    app()->register(TranscriptServiceProvider::class);
    $this->owners = new OwnerContractsDouble;
    foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
        app()->instance($contract, $this->owners);
    }
    ChatomConfig::override(['chatom.actors.providers' => [HumanProvider::class, AssistantProvider::class],
        'chatom.drivers.broadcast' => 'null', 'chatom.default_space' => ThreadedDefaultSpace::class]);
    \Chatom\Tests\Fixtures\AgenToolsChatom\migrateLifecycleForTests();
    $this->channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => I2_HUMAN]);
    foreach ([i2Human(), i2Assistant()] as $actor) {
        ChannelMember::query()->create(['channel_id' => $this->channel->getKey(), 'actor_type' => $actor->type,
            'actor_id' => $actor->id, 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    }
});

function i2Human(): ActorRef
{
    return ActorRef::of('user', I2_HUMAN);
}
function i2Assistant(): ActorRef
{
    return ActorRef::of('agentools', OwnerContractsDouble::ASSISTANT);
}
function i2Channel(): ChannelId
{
    return ChannelId::from(test()->channel->getKey());
}
function i2Space(): SpaceId
{
    return SpaceId::from('default');
}
function i2Identity(int $version = 1, ?string $previous = null, string $state = 'final'): ResponseIdentity
{
    return ResponseIdentity::fromArray(['assistant_ref' => OwnerContractsDouble::ASSISTANT, 'session_ref' => 'session-private',
        'turn_ref' => 'turn-private', 'response_version' => $version, 'state' => $state,
        'supersedes' => $previous === null ? null : ['owner' => 'chatom', 'id' => $previous, 'channel_id' => i2Channel()->value]]);
}
function i2Node(string $slug, array $data, string $instance = 'ref', ?int $version = null): array
{
    $codec = TranscriptPlugin::CODECS[$slug];
    $version ??= $slug === 'agentools.ai-citation' ? 3 : 2;

    return ['type' => 'extension', 'attrs' => ['ext' => $slug, 'instanceId' => $instance, 'version' => $version,
        'fallbackText' => $codec::FALLBACK, 'data' => $data, 'disclosure' => 'owner']];
}
function i2Document(ResponseIdentity $identity, array $nodes = [], string $body = 'Visible answer'): MessageDocument
{
    return new MessageDocument(1, [...MessageDocument::fromPlainText($body)->content,
        i2Node('agentools.response', $identity->toArray(), 'response', 1), ...$nodes]);
}
function i2Command(ResponseIdentity $identity, MessageDocument $document, string $key = 'i2:response:1', ?MessageId $parent = null, ?MessageId $reply = null): SendMessage
{
    test()->owners->attest(i2Space(), i2Channel(), i2Assistant(), $identity, $document);

    return new SendMessage(i2Channel(), i2Assistant(), $document, i2Space(), $key, parent: $parent, replyTo: $reply,
        contributions: [ResponseBinding::KEY => [new ResponseBinding($identity)]]);
}
function i2Grant(SourceReference $ref, ActorRef $viewer, bool $allowed = true): void
{
    test()->owners->grants['default'][(string) $viewer][$ref->key()] = $allowed;
}
function i2Viewer(string $message): array
{
    return app(TranscriptProjector::class)->projectForViewer(I2_HUMAN, [['space' => 'default', 'actorType' => 'user',
        'messageId' => $message, 'instanceId' => 'ref'], ['space' => 'default', 'actorType' => 'user',
            'messageId' => $message, 'instanceId' => 'response']]);
}

it('roundtrips three typed refs and separates internal identity from public metadata', function (): void {
    $refs = [];
    foreach (['agentools.ai-citation' => 'knowledge', 'agentools.artifact-ref' => 'files', 'agentools.action-ref' => 'actions'] as $slug => $owner) {
        $ref = SourceReference::fromArray(['owner' => $owner, 'id' => 'private-'.$owner]);
        i2Grant($ref, i2Assistant());
        i2Grant($ref, i2Human());
        $refs[] = i2Node($slug, ['source' => $ref->toArray()], $owner);
        $codec = new (TranscriptPlugin::CODECS[$slug]);
        expect($codec->encode($codec->decode(['source' => $ref->toArray()])))->toBe(['source' => $ref->toArray()]);
    }
    $identity = i2Identity();
    $document = i2Document($identity, $refs);
    $result = app(Messages::class)->send(i2Command($identity, $document));
    $snapshot = app(MessageSnapshotReader::class)->find(i2Space(), $result->message->id);
    expect($snapshot->content->toArray())->toBeSameJson($document->toArray());
    $shared = json_encode([$result->message->content->toArray(), array_map(fn ($node) => $node->toArray(), $result->message->nodes)]);
    expect($shared)->not->toContain('session-private', 'turn-private', 'private-knowledge', 'private-files', 'private-actions');
    $projection = app(TranscriptProjector::class)->projectForViewer(I2_HUMAN, array_map(fn (array $node): array => [
        'space' => 'default', 'actorType' => 'user', 'messageId' => $result->message->id->value,
        'instanceId' => $node['attrs']['instanceId']], $document->content === [] ? [] : array_slice($document->content, 1)));
    expect($projection[$result->message->id->value]['response'])->toBe(['response_version' => 1, 'state' => 'final', 'supersedes' => null])
        ->and($projection[$result->message->id->value]['files']['source'])->toBe(['owner' => 'files', 'id' => 'private-files']);
});

// Each dimension targets a distinct disclosure class rather than duplicating syntactic invalid inputs.
it('rejects private transcript fields before persistence', function (string $field): void {
    $identity = i2Identity();
    $node = i2Node('agentools.ai-citation', ['source' => ['owner' => 'knowledge', 'id' => 'doc'], $field => 'PRIVATE-SENTINEL']);
    $command = i2Command($identity, i2Document($identity, [$node]));
    expect(fn () => app(Messages::class)->send($command))->toThrow(MessageRejectedException::class)
        ->and(Message::query()->count())->toBe(0);
})->with(['credentials', 'prompt', 'chain_of_thought', 'provider_continuation', 'private_tool_args', 'raw_retrieval', 'metadata']);

it('rejects nested URLs bytes arbitrary metadata and fallback snapshots', function (): void {
    foreach ([['owner' => 'files', 'id' => 'file', 'url' => 'https://private'], ['owner' => 'files', 'id' => 'file', 'bytes' => 'PRIVATE']] as $source) {
        $codec = new ArtifactCodec;
        expect(fn () => $codec->decode(['source' => $source]))->toThrow(NodePayloadException::class);
    }
    $identity = i2Identity();
    $node = i2Node('agentools.ai-citation', ['source' => ['owner' => 'knowledge', 'id' => 'doc']]);
    $node['attrs']['fallbackText'] = 'PRIVATE-SNAPSHOT';
    expect(fn () => app(Messages::class)->send(i2Command($identity, i2Document($identity, [$node]))))->toThrow(MessageRejectedException::class);
});

it('rejects client-assigned assistant session and turn refs without the trusted binding', function (): void {
    $identity = i2Identity();
    $document = i2Document($identity);
    expect(fn () => app(Messages::class)->send(new SendMessage(i2Channel(), i2Human(), $document)))->toThrow(MessageRejectedException::class)
        ->and(fn () => app(Messages::class)->send(new SendMessage(i2Channel(), i2Assistant(), $document)))->toThrow(MessageRejectedException::class);
    $command = i2Command($identity, $document);
    $forged = i2Identity()->toArray();
    $forged['turn_ref'] = 'spoofed-turn';
    expect(fn () => app(Messages::class)->send(new SendMessage(i2Channel(), i2Assistant(), i2Document(ResponseIdentity::fromArray($forged)),
        contributions: $command->contributions)))->toThrow(MessageRejectedException::class)
        ->and(Message::query()->count())->toBe(0);
});

it('does not allow a client edit to inject trusted response refs into a human message', function (): void {
    expect(interface_exists(MessageContentData::class))->toBeTrue();
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Human'));
    expect(fn () => app(Messages::class)->edit(new EditMessage($human->message->id, i2Human(), i2Document(i2Identity()), 1)))
        ->toThrow(MessageRejectedException::class);
});

it('denies Files refs through the owner contract without copying bytes', function (): void {
    $identity = i2Identity();
    $file = SourceReference::fromArray(['owner' => 'files', 'id' => 'denied-file']);
    $document = i2Document($identity, [i2Node('agentools.artifact-ref', ['source' => $file->toArray()])]);
    expect(fn () => app(Messages::class)->send(i2Command($identity, $document)))->toThrow(MessageRejectedException::class)
        ->and(Message::query()->count())->toBe(0);
});

it('rechecks source visibility for each viewer and redacts revoked refs without fallback disclosure', function (): void {
    $identity = i2Identity();
    $source = SourceReference::fromArray(['owner' => 'knowledge', 'id' => 'private-source']);
    i2Grant($source, i2Assistant());
    i2Grant($source, i2Human());
    $message = app(Messages::class)->send(i2Command($identity, i2Document($identity, [i2Node('agentools.ai-citation', ['source' => $source->toArray()])])))->message;
    expect(i2Viewer($message->id->value)[$message->id->value]['ref']['source'])->toBe($source->toArray());
    $this->getJson(route('chatom.messages.show', ['message' => $message->id->value]), ['X-I2-Actor' => I2_HUMAN])
        ->assertOk()->assertJsonPath('data.viewer_state.ai-citation.ref.source', $source->toArray())
        ->assertJsonPath('data.viewer_state.response.response.response_version', 1);
    i2Grant($source, i2Human(), false);
    expect(i2Viewer($message->id->value)[$message->id->value]['ref'])->toBe(['redacted' => true]);
    $shown = $this->getJson(route('chatom.messages.show', ['message' => $message->id->value]), ['X-I2-Actor' => I2_HUMAN])->assertOk();
    $history = $this->getJson(route('chatom.messages.index', ['channel' => i2Channel()->value]), ['X-I2-Actor' => I2_HUMAN])->assertOk();
    $shown->assertJsonPath('data.viewer_state.ai-citation.ref.redacted', true);
    $history->assertJsonPath('data.0.viewer_state.ai-citation.ref.redacted', true);
    foreach ([$shown, $history] as $response) {
        expect($response->getContent())->not->toContain('private-source', 'session-private', 'turn-private');
    }
});

it('pins owning input citations to an exact current revision at send and display', function (): void {
    $messages = app(Messages::class);
    $input = $messages->send(new SendMessage(i2Channel(), i2Human(), MessageDocument::fromPlainText('Original input'), i2Space()))->message;
    $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => $input->id->value, 'channel_id' => i2Channel()->value]);
    expect(fn () => TranscriptNodes::citation($source, 0, 'ref'))->toThrow(NodePayloadException::class);
    $foreign = SourceReference::fromArray(['owner' => 'files', 'id' => 'document']);
    expect(fn () => TranscriptNodes::citation($foreign, 1, 'ref'))->toThrow(NodePayloadException::class);
    $identity = i2Identity();
    $document = i2Document($identity, [TranscriptNodes::citation($source, $input->revision, 'ref')]);
    $reply = $messages->send(i2Command($identity, $document))->message;
    expect(i2Viewer($reply->id->value)[$reply->id->value]['ref'])->toBe(['source' => $source->toArray(), 'source_revision' => $input->revision]);

    $messages->edit(new EditMessage($input->id, i2Human(), MessageDocument::fromPlainText('Changed input'),
        expectedRevision: $input->revision, space: i2Space()));
    expect(i2Viewer($reply->id->value)[$reply->id->value]['ref'])->toBe(['redacted' => true]);
    $before = Message::query()->count();
    expect(fn () => $messages->send(i2Command($identity, $document, 'stale-citation')))->toThrow(MessageRejectedException::class)
        ->and(Message::query()->count())->toBe($before);
});

it('requires current owning knowledge revision and grant for a pinned external citation', function (): void {
    $source = SourceReference::fromArray(['owner' => 'knowledge', 'id' => 'published-section']);
    i2Grant($source, i2Assistant());
    i2Grant($source, i2Human());
    $this->owners->currentRevisions[$source->key()] = 7;
    $identity = i2Identity();
    $stale = i2Document($identity, [TranscriptNodes::citation($source, 6, 'ref')]);
    expect(fn () => app(Messages::class)->send(i2Command($identity, $stale, 'wrong-owner-revision')))->toThrow(MessageRejectedException::class);
    $document = i2Document($identity, [TranscriptNodes::citation($source, 7, 'ref')]);
    $reply = app(Messages::class)->send(i2Command($identity, $document))->message;
    expect(i2Viewer($reply->id->value)[$reply->id->value]['ref'])->toBe(['source' => $source->toArray(), 'source_revision' => 7]);
    $this->owners->currentRevisions[$source->key()] = 8;
    expect(i2Viewer($reply->id->value)[$reply->id->value]['ref'])->toBe(['redacted' => true]);
    $this->owners->currentRevisions[$source->key()] = 7;
    i2Grant($source, i2Human(), false);
    expect(i2Viewer($reply->id->value)[$reply->id->value]['ref'])->toBe(['redacted' => true]);
});

it('does not project a stale transcript when the outer message changes during owner authorization', function (string $change): void {
    $identity = i2Identity();
    $ref = SourceReference::fromArray(['owner' => 'files', 'id' => 'owner-file']);
    i2Grant($ref, i2Assistant());
    i2Grant($ref, i2Human());
    $message = app(Messages::class)->send(i2Command($identity, i2Document($identity, [i2Node('agentools.artifact-ref', ['source' => $ref->toArray()])])))->message;
    $mutate = static function () use ($message, $change): void {
        match ($change) {
            'hide' => Message::query()->whereKey($message->id->value)->update(['status' => 'hidden']),
            'edit' => Message::query()->whereKey($message->id->value)->increment('revision'),
            'delete' => Message::query()->whereKey($message->id->value)->delete(),
            'membership' => ChannelMember::query()->where('channel_id', i2Channel()->value)->where('actor_type', 'user')->update(['left_at' => now()]),
        };
    };
    app()->instance(OwnerVisibility::class, new class($this->owners, $mutate) implements OwnerVisibility
    {
        public function __construct(private OwnerVisibility $owner, private Closure $mutate) {}

        public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
        {
            $grants = $this->owner->visible($space, $viewer, $sources);
            ($this->mutate)();

            return $grants;
        }
    });
    expect(i2Viewer($message->id->value))->toBe([]);
})->with(['hide', 'edit', 'delete', 'membership']);

it('rechecks native citation visibility after an external owner round trip', function (): void {
    $source = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Cited source'))->message;
    $native = SourceReference::fromArray(['owner' => 'chatom', 'id' => $source->id->value, 'channel_id' => i2Channel()->value]);
    $file = SourceReference::fromArray(['owner' => 'files', 'id' => 'owner-file']);
    i2Grant($file, i2Human());
    app()->instance(OwnerVisibility::class, new class($this->owners, $source->id->value) implements OwnerVisibility
    {
        public function __construct(private OwnerVisibility $owner, private string $message) {}

        public function visible(SpaceId $space, ActorRef $viewer, array $sources): array
        {
            $grants = $this->owner->visible($space, $viewer, $sources);
            Message::query()->whereKey($this->message)->update(['status' => 'hidden']);

            return $grants;
        }
    });
    expect(app(SourceAccess::class)->visible(i2Space(), i2Human(), [$native, $file]))
        ->toBe([$native->key() => false, $file->key() => true]);
});

it('separately authorizes referenced messages in private channels and hidden children', function (): void {
    $root = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Visible parent'))->message;
    $source = app(Messages::class)->send(new SendMessage(i2Channel(), i2Human(), MessageDocument::fromPlainText('Child transcript'), parent: $root->id))->message;
    expect($source->threadRoot->value)->toBe($root->id->value);
    $ref = SourceReference::fromArray(['owner' => 'chatom', 'id' => $source->id->value, 'channel_id' => i2Channel()->value]);
    $identity = i2Identity();
    $document = i2Document($identity, [i2Node('agentools.ai-citation', ['source' => $ref->toArray()])]);
    $message = app(Messages::class)->send(i2Command($identity, $document))->message;
    Message::query()->whereKey($source->id->value)->update(['status' => 'hidden']);
    expect(i2Viewer($message->id->value)[$message->id->value]['ref'])->toBe(['redacted' => true]);
    expect(fn () => app(Messages::class)->send(i2Command($identity, $document, 'hidden:new')))->toThrow(MessageRejectedException::class);
    Message::query()->whereKey($source->id->value)->update(['status' => 'sent']);
    ChannelMember::query()->where('channel_id', i2Channel()->value)->where('actor_type', 'user')->update(['left_at' => now()]);
    expect(i2Viewer($message->id->value))->toBe([]);
});

it('preserves human AI replies threads and visible system events with ordinary membership and grants', function (): void {
    $messages = app(Messages::class);
    $human = $messages->send(SendMessage::text(i2Channel(), i2Human(), 'Question'))->message;
    $identity = i2Identity();
    $ai = $messages->send(i2Command($identity, i2Document($identity), parent: $human->id, reply: $human->id))->message;
    $reply = $messages->send(new SendMessage(i2Channel(), i2Human(), MessageDocument::fromPlainText('Thanks'), parent: $ai->id, replyTo: $ai->id))->message;
    $system = $messages->send(new SendMessage(i2Channel(), i2Human(), MessageDocument::fromPlainText('Visible event'), type: MessageType::System))->message;
    expect($ai->parent->value)->toBe($human->id->value)->and($ai->replyTo->value)->toBe($human->id->value)
        ->and($ai->threadRoot->value)->toBe($human->id->value)->and($reply->threadRoot->value)->toBe($human->id->value)
        ->and($reply->replyTo->value)->toBe($ai->id->value)->and($system->type)->toBe(MessageType::System);
    $page = app(ViewerMessageReader::class)->history(new ViewerMessageHistory(i2Space(), i2Channel(), i2Human()));
    expect(array_map(fn ($v) => $v->id->value, $page->items))->toContain($system->id->value, $human->id->value, $ai->id->value, $reply->id->value);
    ChannelMember::query()->where('channel_id', i2Channel()->value)->where('actor_type', 'agentools')->update(['left_at' => now()]);
    expect(fn () => $messages->send(i2Command($identity, i2Document($identity), 'after:revoke')))->toThrow(NotAMemberException::class);
});

it('uses a new visible message with supersedes for a response version and never advances reads on retry', function (): void {
    $messages = app(Messages::class);
    $human = $messages->send(SendMessage::text(i2Channel(), i2Human(), 'Question'))->message;
    $reads = app(ReadState::class);
    $reads->markRead(new MarkRead(i2Channel(), i2Human(), $human->id));
    $identity = i2Identity();
    $command = i2Command($identity, i2Document($identity));
    $first = $messages->send($command);
    $before = ChannelMember::query()->where('channel_id', i2Channel()->value)->where('actor_type', 'user')->first()->getAttributes();
    $unread = $reads->unreadCount(new UnreadCount(i2Channel(), i2Human()));
    $retry = $messages->send($command);
    $after = ChannelMember::query()->where('channel_id', i2Channel()->value)->where('actor_type', 'user')->first()->getAttributes();
    expect($retry->message->id->value)->toBe($first->message->id->value)->and($retry->receipt)->toBe(ReceiptCode::Replayed)
        ->and($after)->toBe($before)->and($reads->unreadCount(new UnreadCount(i2Channel(), i2Human())))->toBe($unread)
        ->and($unread)->toBe(1)->and(Message::query()->count())->toBe(2);
    $changed = i2Command($identity, i2Document($identity, body: 'Changed under old key'));
    expect(fn () => $messages->send($changed))->toThrow(ReceiptConflictException::class)
        ->and(Message::query()->count())->toBe(2);
    $v2 = i2Identity(2, $first->message->id->value, 'interrupted');
    $second = $messages->send(i2Command($v2, i2Document($v2, body: 'New visible response'), 'i2:response:2'));
    expect($second->message->id->value)->not->toBe($first->message->id->value)
        ->and(i2Viewer($second->message->id->value)[$second->message->id->value]['response']['supersedes']['id'])->toBe($first->message->id->value);
});

it('upgrades stored ref versions and preserves unknown nodes losslessly through ordinary human edits', function (): void {
    $reference = ['owner' => 'knowledge', 'id' => 'v1-ref'];
    expect((new ReferenceV1ToV2)->upgrade(['ref' => $reference]))->toBe(['source' => $reference])
        ->and(fn () => (new ReferenceV1ToV2)->upgrade(['ref' => $reference, 'prompt' => 'PRIVATE']))->toThrow(NodePayloadException::class);
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Human'))->message;
    $unknown = ['type' => 'extension', 'attrs' => ['ext' => 'other.future', 'instanceId' => 'future', 'version' => 99,
        'fallbackText' => 'Future public node', 'data' => ['preserve' => ['nested' => true]]]];
    $v1Node = i2Node('agentools.ai-citation', ['ref' => $reference], 'v1', 1);
    $stored = new MessageDocument(1, [...$human->content->content, $unknown, $v1Node]);
    Message::query()->whereKey($human->id->value)->update(['content' => $stored->toArray()]);
    $snapshot = app(MessageSnapshotReader::class)->find(i2Space(), $human->id);
    expect($snapshot->content->toArray())->toBeSameJson($stored->toArray());
    $view = app(Messages::class)->find(new FindMessage($human->id));
    expect($view->nodes[1]->version)->toBe(3)->and($view->nodes[0]->data)->toBe(['preserve' => ['nested' => true]]);
});

it('keeps unknown content during human edits while rejecting edits of an existing AI response', function (): void {
    $messages = app(Messages::class);
    $human = $messages->send(SendMessage::text(i2Channel(), i2Human(), 'Human'))->message;
    $unknown = ['type' => 'extension', 'attrs' => ['ext' => 'other.future', 'instanceId' => 'future', 'version' => 99,
        'fallbackText' => 'Future public node', 'data' => ['preserve' => ['nested' => true]]]];
    Message::query()->whereKey($human->id->value)->update(['content' => (new MessageDocument(1, [$unknown]))->toArray()]);
    $edit = new MessageDocument(1, [...MessageDocument::fromPlainText('Edited human')->content, $unknown]);
    $edited = $messages->edit(new EditMessage($human->id, i2Human(), $edit, 1));
    expect($edited->content->content[1])->toBeSameJson($unknown);
    $ai = $messages->send(i2Command(i2Identity(), i2Document(i2Identity())))->message;
    expect(fn () => $messages->edit(new EditMessage($ai->id, i2Assistant(), MessageDocument::fromPlainText('Overwrite'), 1)))
        ->toThrow(MessageRejectedException::class, 'response_requires_new_message');
});

it('blocks spoofing through reserved metadata and authenticates no assistant from client requests', function (): void {
    expect(app(AssistantProvider::class)->fromRequest(Request::create('/', parameters: ['assistant_ref' => OwnerContractsDouble::ASSISTANT])))->toBeNull();
    expect(fn () => app(Messages::class)->send(new SendMessage(i2Channel(), i2Human(), MessageDocument::fromPlainText('Human'),
        extraData: ['agentools' => ['session_ref' => 'spoofed']])))->toThrow(MessageRejectedException::class, 'reserved_metadata');
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Human'))->message;
    expect(fn () => app(Messages::class)->edit(new EditMessage($human->id, i2Human(), $human->content, 1,
        extraData: ['agentools.response' => ['turn_ref' => 'spoofed']])))->toThrow(MessageRejectedException::class, 'reserved_metadata');
});

// All terminal states are valid display outcomes; they are not delivery receipt states.
it('represents terminal response states without introducing delivery state', function (string $state): void {
    $identity = i2Identity(state: $state);
    $message = app(Messages::class)->send(i2Command($identity, i2Document($identity)))->message;
    expect(i2Viewer($message->id->value)[$message->id->value]['response']['state'])->toBe($state);
})->with(['final', 'interrupted', 'failed', 'cancelled']);

it('requires monotonic versions and a visible previous response of the same assistant session and turn', function (): void {
    foreach ([['response_version' => 0], ['state' => 'sending'], ['response_version' => 2]] as $change) {
        expect(fn () => ResponseIdentity::fromArray([...i2Identity()->toArray(), ...$change]))->toThrow(NodePayloadException::class);
    }
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Not a response'))->message;
    $identity = i2Identity(2, $human->id->value);
    expect(fn () => app(Messages::class)->send(i2Command($identity, i2Document($identity))))->toThrow(MessageRejectedException::class, 'invalid_supersedes');
});

it('does not anchor AI replies or parents to a hidden message or to another channel', function (string $reference): void {
    $messages = app(Messages::class);
    $human = $messages->send(SendMessage::text(i2Channel(), i2Human(), 'Hidden parent'))->message;
    Message::query()->whereKey($human->id->value)->update(['status' => 'hidden']);
    $identity = i2Identity();
    expect(fn () => $messages->send(i2Command($identity, i2Document($identity), parent: $reference === 'parent' ? $human->id : null,
        reply: $reference === 'reply' ? $human->id : null)))->toThrow(MessageRejectedException::class);
})->with(['parent', 'reply']);

it('checks the source channel separately from the visible destination parent', function (): void {
    $messages = app(Messages::class);
    $private = Channel::query()->create(['type' => 'team', 'created_by_type' => 'agentools', 'created_by_id' => OwnerContractsDouble::ASSISTANT]);
    ChannelMember::query()->create(['channel_id' => $private->getKey(), 'actor_type' => 'agentools', 'actor_id' => OwnerContractsDouble::ASSISTANT,
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    $privateMessage = $messages->send(SendMessage::text(ChannelId::from($private->getKey()), i2Assistant(), 'PRIVATE-CHILD'))->message;
    $source = SourceReference::fromArray(['owner' => 'chatom', 'channel_id' => $private->getKey(), 'id' => $privateMessage->id->value]);
    $identity = i2Identity();
    $ai = $messages->send(i2Command($identity, i2Document($identity, [i2Node('agentools.ai-citation', ['source' => $source->toArray()])])))->message;
    expect(i2Viewer($ai->id->value)[$ai->id->value]['ref'])->toBe(['redacted' => true]);
    $this->getJson(route('chatom.messages.show', ['message' => $ai->id->value]), ['X-I2-Actor' => I2_HUMAN])->assertOk();
    expect($this->getJson(route('chatom.messages.show', ['message' => $privateMessage->id->value]), ['X-I2-Actor' => I2_HUMAN])->status())->toBe(404);
});

it('redacts stored metadata and fallback on future and unregistered owner-only nodes without rewriting them', function (): void {
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Public'))->message;
    foreach (['agentools.ai-citation', 'retired.private'] as $slug) {
        $node = ['type' => 'extension', 'attrs' => ['ext' => $slug, 'instanceId' => 'future', 'version' => 99,
            'data' => ['metadata' => 'PRIVATE-STORED'], 'fallbackText' => 'PRIVATE-STORED', 'source' => ['id' => 'PRIVATE-STORED'], 'disclosure' => 'owner']];
        $stored = new MessageDocument(1, [$node]);
        Message::query()->whereKey($human->id->value)->update(['content' => $stored->toArray(), 'body' => 'PRIVATE-STORED']);
        $shown = $this->getJson(route('chatom.messages.show', ['message' => $human->id->value]), ['X-I2-Actor' => I2_HUMAN])->assertOk();
        expect($shown->getContent())->not->toContain('PRIVATE-STORED')
            ->and(app(MessageSnapshotReader::class)->find(i2Space(), $human->id)->content->toArray())->toBeSameJson($stored->toArray());
    }
});

it('delivers safe realtime and notification projections through the real Chatom relay', function (): void {
    $spy = new stdClass;
    $spy->broadcasts = $spy->notifications = [];
    DriverTesting::register(app(), 'broadcast', 'i2-broadcast', static fn () => new class($spy) implements BroadcastDriver
    {
        public function __construct(private stdClass $spy) {}

        public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
        {
            $this->spy->broadcasts[] = $payload;
        }

        public function toUser(ActorRef $actor, string $event, array $payload): void
        {
            $this->spy->broadcasts[] = $payload;
        }

        public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
    });
    DriverTesting::register(app(), 'push', 'i2-push', static fn () => new class($spy) implements PushDriver
    {
        public function __construct(private stdClass $spy) {}

        public function send(ActorRef $recipient, PushNotificationData $notification): void
        {
            $this->spy->notifications[] = $notification;
        }

        public function sendBulk(array $recipients, PushNotificationData $notification): void
        {
            throw new LogicException('Bulk is not used by Chatom.');
        }
    });
    ChatomConfig::override(['chatom.drivers.broadcast' => 'i2-broadcast', 'chatom.drivers.push' => 'i2-push']);
    Bus::fake([WakePushRelay::class]);
    $identity = i2Identity();
    $source = SourceReference::fromArray(['owner' => 'files', 'id' => 'PRIVATE-FILE']);
    i2Grant($source, i2Assistant());
    $message = app(Messages::class)->send(i2Command($identity, i2Document($identity, [i2Node('agentools.artifact-ref', ['source' => $source->toArray()])])))->message;
    // The push path rereads the current canonical snapshot; no owner-only metadata/fallback is copied to the driver.
    $stored = app(MessageSnapshotReader::class)->find(i2Space(), $message->id)->content->toArray();
    $stored['content'][2]['attrs']['fallbackText'] = 'PRIVATE-REVOKED-FALLBACK';
    $stored['content'][2]['attrs']['data']['metadata'] = 'PRIVATE-REVOKED-METADATA';
    Message::query()->whereKey($message->id->value)->update(['content' => $stored, 'body' => 'PRIVATE-REVOKED-FALLBACK']);
    app(DeliveryRelay::class)->processSpace(i2Space(), 30);
    expect($spy->broadcasts)->not->toBeEmpty()->and($spy->notifications)->toHaveCount(1);
    $egress = json_encode([$spy->broadcasts, $spy->notifications], JSON_THROW_ON_ERROR);
    expect($egress)->not->toContain('PRIVATE-FILE', 'session-private', 'turn-private', 'PRIVATE-REVOKED')
        ->and($spy->notifications[0]->body)->toContain('Visible answer', '[Artifact]');
});

it('returns a content-free 422 for HTTP spoofing of trusted refs and preserves human sends without owner APIs', function (): void {
    $this->postJson(route('chatom.messages.store', ['channel' => i2Channel()->value]), ['content' => i2Document(i2Identity())->toArray()], ['X-I2-Actor' => I2_HUMAN])
        ->assertStatus(422)->assertJsonPath('reason', 'agentools.chatom.untrusted_response');
    foreach ([AssistantDirectory::class, OwnerVisibility::class, ResponseAuthority::class] as $contract) {
        app()->instance($contract, new UnavailableOwners);
    }
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Human without AI owner'));
    expect($human->message->body)->toBe('Human without AI owner');
});

it('applies ordinary muted-member restrictions to an AI actor', function (): void {
    ChannelMember::query()->where('channel_id', i2Channel()->value)->where('actor_type', 'agentools')->update(['muted_until' => now()->addHour()]);
    expect(fn () => app(Messages::class)->send(i2Command(i2Identity(), i2Document(i2Identity()))))
        ->toThrow(MessageRejectedException::class);
    expect(Message::query()->count())->toBe(0);
});

it('reauthorizes owner refs before persistence instead of retaining a validation-time grant', function (): void {
    $source = SourceReference::fromArray(['owner' => 'files', 'id' => 'revoked-between-checks']);
    i2Grant($source, i2Assistant());
    $this->owners->revokeAfterVisibility = true;
    $identity = i2Identity();
    $node = TranscriptNodes::reference('agentools.artifact-ref', $source, 'ref');
    expect(fn () => app(Messages::class)->send(i2Command($identity, i2Document($identity, [$node]))))
        ->toThrow(MessageRejectedException::class, 'source_unavailable');
    expect($this->owners->visibilityCalls)->toBe(2)->and(Message::query()->count())->toBe(0);
});

it('uses the real node upgrade command and preserves the adjacent unknown node', function (): void {
    $human = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'V1'))->message;
    $unknown = ['type' => 'extension', 'attrs' => ['ext' => 'other.future', 'instanceId' => 'future', 'version' => 99,
        'fallbackText' => 'Future public node', 'data' => ['preserve' => true]]];
    $source = ['owner' => 'knowledge', 'id' => 'v1-source'];
    $stored = new MessageDocument(1, [$unknown, i2Node('agentools.ai-citation', ['ref' => $source], 'ref', 1)]);
    Message::query()->whereKey($human->id->value)->update(['content' => $stored->toArray()]);
    $this->artisan('chatom:nodes:upgrade', ['--node' => 'agentools.ai-citation', '--space' => ['default']])->assertExitCode(0);
    $snapshot = app(MessageSnapshotReader::class)->find(i2Space(), $human->id);
    expect($snapshot->content->content[0])->toBeSameJson($unknown)
        ->and($snapshot->content->content[1]['attrs']['version'])->toBe(3)
        ->and($snapshot->content->content[1]['attrs']['data'])->toBeSameJson(['source' => $source]);
});

it('keeps chatom source channel grants distinct when a batch repeats a message id', function (): void {
    $source = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Source'))->message;
    $other = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => I2_HUMAN]);
    foreach ([i2Human(), i2Assistant()] as $actor) {
        ChannelMember::query()->create(['channel_id' => $other->getKey(), 'actor_type' => $actor->type,
            'actor_id' => $actor->id, 'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true]);
    }
    $valid = SourceReference::fromArray(['owner' => 'chatom', 'id' => $source->id->value, 'channel_id' => i2Channel()->value]);
    $invalid = SourceReference::fromArray(['owner' => 'chatom', 'id' => $source->id->value, 'channel_id' => $other->getKey()]);
    $grants = app(SourceAccess::class)->visible(i2Space(), i2Assistant(), [$valid, $invalid]);
    expect($grants[$valid->key()])->toBeTrue()->and($grants[$invalid->key()])->toBeFalse();
    $identity = i2Identity();
    $content = i2Document($identity, [i2Node('agentools.ai-citation', ['source' => $valid->toArray()], 'valid'),
        i2Node('agentools.ai-citation', ['source' => $invalid->toArray()], 'invalid')]);
    expect(fn () => app(Messages::class)->send(i2Command($identity, $content)))->toThrow(MessageRejectedException::class);
    $saved = app(Messages::class)->send(i2Command($identity, i2Document($identity, [i2Node('agentools.ai-citation', ['source' => $valid->toArray()], 'valid')])))->message;
    // Historical/imported canonical content still needs the same pair-bound check at viewer projection.
    Message::query()->whereKey($saved->id->value)->update(['content' => $content->toArray()]);
    $state = app(TranscriptProjector::class)->projectForViewer(I2_HUMAN, array_map(static fn (string $instance): array => [
        'space' => 'default', 'actorType' => 'user', 'messageId' => $saved->id->value, 'instanceId' => $instance], ['valid', 'invalid']));
    expect($state[$saved->id->value]['valid']['source'])->toBe($valid->toArray())
        ->and($state[$saved->id->value]['invalid'])->toBe(['redacted' => true]);
});

it('batches pinned chatom source revision verification instead of issuing N+1 queries', function (): void {
    $nodes = [];
    $sources = [];

    for ($i = 0; $i < 5; $i++) {
        $msg = app(Messages::class)->send(SendMessage::text(i2Channel(), i2Human(), 'Pinned source '.$i))->message;
        $ref = ['owner' => 'chatom', 'id' => $msg->id->value, 'channel_id' => i2Channel()->value];
        $sources[] = ['source' => $ref, 'source_revision' => $msg->revision];
        $nodes[] = i2Node('agentools.ai-citation', ['source' => $ref, 'source_revision' => $msg->revision], 'pin-'.$i);
    }

    $identity = i2Identity();
    $content = i2Document($identity, $nodes);

    $messagesTable = app(SpaceDefinitions::class)->get(i2Space())->table('messages');
    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $saved = app(Messages::class)->send(i2Command($identity, $content))->message;
        $messageQueries = collect(DB::getQueryLog())
            ->map(static fn (array $q): string => str_replace('`', '"', strtolower($q['query'])))
            ->filter(static fn (string $sql): bool => str_starts_with(trim($sql), 'select')
                && str_contains($sql, '"'.$messagesTable.'"'));
        $batchedPinSelects = $messageQueries->filter(static fn (string $sql): bool => str_contains($sql, ' in ('))->count();
        $singleRowLookups = $messageQueries->filter(static fn (string $sql): bool => str_contains($sql, '"id" = ?'))->count();
    } finally {
        DB::disableQueryLog();
    }

    expect($saved->id->value)->not->toBe('')
        ->and($batchedPinSelects)->toBeGreaterThanOrEqual(2)
        ->and($singleRowLookups)->toBeLessThanOrEqual(2);

    // Tampered pin revision across multiple nodes still fails closed.
    $badNodes = $nodes;
    $badNodes[3] = i2Node('agentools.ai-citation', ['source' => $sources[3]['source'], 'source_revision' => $sources[3]['source_revision'] + 99], 'pin-bad');
    $badIdentity = i2Identity(2, $saved->id->value);
    expect(fn () => app(Messages::class)->send(i2Command($badIdentity, i2Document($badIdentity, $badNodes), 'i2:response:2')))
        ->toThrow(MessageRejectedException::class, 'agentools.chatom.invalid_transcript');
});
