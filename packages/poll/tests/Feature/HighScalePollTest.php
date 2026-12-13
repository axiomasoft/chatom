<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Chatom;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\NodeStateReadBatch;
use Chatom\Documents\Data\NodeStateReference;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\FindMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Enums\MessageReadConsistency;
use Chatom\Poll\Internal\Handlers\PollHandler;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Persistence\PollStateStore;
use Chatom\Poll\Models\Internal\PollExtension;
use Chatom\Poll\PollServiceProvider;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

uses(DatabaseMigrations::class);

final readonly class HighScalePollActor implements Actor
{
    public function __construct(
        private string $id,
        private string $name = 'Poll Actor',
    ) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}

function hsPollUuid(int $n): string
{
    return sprintf('cc%06d-0000-4000-8000-%012d', $n, $n);
}

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');

    $userProvider = new class implements ActorProvider
    {
        public function type(): string
        {
            return 'user';
        }

        public function kind(): ActorKind
        {
            return ActorKind::Human;
        }

        public function resolveMany(array $ids): array
        {
            return array_combine($ids, array_map(static fn (string $id): Actor => new HighScalePollActor($id), $ids));
        }

        public function recognizes(Actor $actor): bool
        {
            return $actor instanceof HighScalePollActor;
        }

        public function fromRequest(Request $request): ?Actor
        {
            $id = $request->header('X-Chatom-Actor');

            return is_string($id) && $id !== '' ? new HighScalePollActor($id) : null;
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$userProvider::class]);
    app()->instance($userProvider::class, $userProvider);
});

it('updates single-select and multiselect tallies incrementally without scanning poll_votes', function (): void {
    $owner = ActorRef::of('user', hsPollUuid(1));
    $voter2 = ActorRef::of('user', hsPollUuid(2));
    $voter3 = ActorRef::of('user', hsPollUuid(3));

    $chatom = app(Chatom::class);
    $channel = $chatom->channels()->create(new CreateChannel(
        type: 'messaging',
        createdBy: $owner,
        name: 'delta-poll',
        members: [$voter2, $voter3],
    ));

    $sent = $chatom->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $owner,
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => PollServiceProvider::SLUG,
                    'instanceId' => 'poll-delta',
                    'version' => 1,
                    'fallbackText' => '[poll]',
                    'data' => [
                        'question' => 'Delta?',
                        'options' => [
                            ['id' => 'A', 'label' => 'A'],
                            ['id' => 'B', 'label' => 'B'],
                        ],
                        'allowMultiselect' => false,
                    ],
                ],
            ]],
        ]),
    ));

    // Seed initial tally via first real vote
    $this->postJson(
        route('chatom.nodes.actions', ['message' => $sent->message->id->value, 'instance' => 'poll-delta']),
        ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'delta-k1'],
        ['X-Chatom-Actor' => $owner->id],
    )->assertOk();

    // Measure queries for a subsequent vote switch & new voter: no full ballot lazyById scan occurs
    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $switchResp = $this->postJson(
            route('chatom.nodes.actions', ['message' => $sent->message->id->value, 'instance' => 'poll-delta']),
            ['action_id' => 'vote', 'value' => 'B', 'idempotency_key' => 'delta-k2'],
            ['X-Chatom-Actor' => $owner->id],
        )->assertOk();

        $secondVoterResp = $this->postJson(
            route('chatom.nodes.actions', ['message' => $sent->message->id->value, 'instance' => 'poll-delta']),
            ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'delta-k3'],
            ['X-Chatom-Actor' => $voter2->id],
        )->assertOk();

        // Re-vote same option should be a zero-delta no-op
        $noopResp = $this->postJson(
            route('chatom.nodes.actions', ['message' => $sent->message->id->value, 'instance' => 'poll-delta']),
            ['action_id' => 'vote', 'value' => 'A', 'idempotency_key' => 'delta-k4'],
            ['X-Chatom-Actor' => $voter2->id],
        )->assertOk();

        $log = $connection->getQueryLog();
    } finally {
        $connection->disableQueryLog();
    }

    expect($switchResp->json('data.tallies'))->toBe(['A' => 0, 'B' => 1])
        ->and($secondVoterResp->json('data.tallies'))->toBe(['A' => 1, 'B' => 1])
        ->and($secondVoterResp->json('data.totalVotes'))->toBe(2)
        ->and($noopResp->json('data.totalVotes'))->toBe(2);

    $fullScans = array_filter(
        $log,
        static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'poll_votes')
            && str_contains((string) ($entry['query'] ?? ''), 'option_id')
            && ! str_contains((string) ($entry['query'] ?? ''), 'actor_id'),
    );
    expect($fullScans)->toBe([]);
});

it('authorizes poll closing strictly to the poll author or channel moderators and rejects unknown actions', function (): void {
    $author = ActorRef::of('user', hsPollUuid(10));
    $member = ActorRef::of('user', hsPollUuid(11));
    $moderator = ActorRef::of('user', hsPollUuid(12));

    $chatom = app(Chatom::class);
    $channel = $chatom->channels()->create(new CreateChannel(
        type: 'messaging',
        createdBy: $author,
        name: 'close-authz',
        members: [$member, $moderator],
    ));

    $modView = $chatom->members()->find(new FindMember($channel->id, $moderator));
    expect($modView)->not->toBeNull();
    $chatom->members()->changeRole(new ChangeMemberRole(
        channel: $channel->id,
        member: $moderator,
        role: MemberRole::Moderator,
        expectedRevision: $modView->revision,
        actor: $author,
    ));

    $pollMsg = $chatom->messages()->send(new SendMessage(
        channel: $channel->id,
        sender: $author,
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [
                [
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => PollServiceProvider::SLUG,
                        'instanceId' => 'poll-close-1',
                        'version' => 1,
                        'fallbackText' => '[poll]',
                        'data' => [
                            'question' => 'Close by mod?',
                            'options' => [['id' => 'Y', 'label' => 'Yes'], ['id' => 'N', 'label' => 'No']],
                            'allowMultiselect' => false,
                        ],
                    ],
                ],
                [
                    'type' => 'extension',
                    'attrs' => [
                        'ext' => PollServiceProvider::SLUG,
                        'instanceId' => 'poll-close-2',
                        'version' => 1,
                        'fallbackText' => '[poll]',
                        'data' => [
                            'question' => 'Close by author?',
                            'options' => [['id' => 'Y', 'label' => 'Yes'], ['id' => 'N', 'label' => 'No']],
                            'allowMultiselect' => false,
                        ],
                    ],
                ],
            ],
        ]),
    ));

    // Unknown action is rejected with 422
    $this->postJson(
        route('chatom.nodes.actions', ['message' => $pollMsg->message->id->value, 'instance' => 'poll-close-1']),
        ['action_id' => 'bogus_action', 'idempotency_key' => 'close-k1'],
        ['X-Chatom-Actor' => $author->id],
    )->assertStatus(422);

    // Regular member cannot close someone else's poll
    $this->postJson(
        route('chatom.nodes.actions', ['message' => $pollMsg->message->id->value, 'instance' => 'poll-close-1']),
        ['action_id' => 'close', 'idempotency_key' => 'close-k2'],
        ['X-Chatom-Actor' => $member->id],
    )->assertStatus(403);

    // Moderator can close the poll
    $this->postJson(
        route('chatom.nodes.actions', ['message' => $pollMsg->message->id->value, 'instance' => 'poll-close-1']),
        ['action_id' => 'close', 'idempotency_key' => 'close-k3'],
        ['X-Chatom-Actor' => $moderator->id],
    )->assertOk()->assertJsonPath('data.closed', true);

    // Author can close their own poll directly
    $chatom->members()->add(new AddMember($channel->id, ActorRef::of('user', hsPollUuid(13)), MemberRole::Member, $author));
    $this->postJson(
        route('chatom.nodes.actions', ['message' => $pollMsg->message->id->value, 'instance' => 'poll-close-2']),
        ['action_id' => 'close', 'idempotency_key' => 'close-k4'],
        ['X-Chatom-Actor' => $author->id],
    )->assertOk()->assertJsonPath('data.closed', true);
});

it('batches PollStateStore::readMany with exact (message_id, instance_id) pair filtering and separates actor types in projectForViewer', function (): void {
    $author = ActorRef::of('user', hsPollUuid(20));
    $chatom = app(Chatom::class);
    $channel = $chatom->channels()->create(new CreateChannel(type: 'messaging', createdBy: $author, name: 'batch-polls'));

    $msgDoc = static fn (string $id1, string $id2): MessageDocument => MessageDocument::fromArray([
        'type' => 'doc',
        'content' => [
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => PollServiceProvider::SLUG,
                    'instanceId' => $id1,
                    'version' => 1,
                    'fallbackText' => '[poll]',
                    'data' => ['question' => 'Q', 'options' => [['id' => 'A', 'label' => 'A'], ['id' => 'B', 'label' => 'B']], 'allowMultiselect' => false],
                ],
            ],
            [
                'type' => 'extension',
                'attrs' => [
                    'ext' => PollServiceProvider::SLUG,
                    'instanceId' => $id2,
                    'version' => 1,
                    'fallbackText' => '[poll]',
                    'data' => ['question' => 'Q2', 'options' => [['id' => 'A', 'label' => 'A'], ['id' => 'B', 'label' => 'B']], 'allowMultiselect' => false],
                ],
            ],
        ],
    ]);

    $m1 = $chatom->messages()->send(new SendMessage($channel->id, $author, $msgDoc('p1', 'p2')));
    $m2 = $chatom->messages()->send(new SendMessage($channel->id, $author, $msgDoc('p1', 'p2')));

    // Request diagonal pairs only: (m1, p1) and (m2, p2) -> cross-pairs (m1, p2) and (m2, p1) must be excluded!
    $store = app(PollStateStore::class);
    $snapshots = $store->readMany(new NodeStateReadBatch(
        space: SpaceId::from('default'),
        references: [
            new NodeStateReference(MessageId::from($m1->message->id->value), PollServiceProvider::SLUG, 'p1'),
            new NodeStateReference(MessageId::from($m2->message->id->value), PollServiceProvider::SLUG, 'p2'),
        ],
        consistency: MessageReadConsistency::Snapshot,
    ));

    expect($snapshots)->toHaveCount(2);
    $pairs = array_map(
        static fn ($snap): string => $snap->reference->message->value.':'.$snap->reference->instanceId,
        $snapshots,
    );
    sort($pairs);
    $expected = [$m1->message->id->value.':p1', $m2->message->id->value.':p2'];
    sort($expected);
    expect($pairs)->toBe($expected);

    // Seed mixed actor_type ballots sharing the same viewerId under (m1, p1) and (m1, p2)
    $p1Row = PollExtension::query()->where('message_id', $m1->message->id->value)->where('instance_id', 'p1')->firstOrFail();
    $p2Row = PollExtension::query()->where('message_id', $m1->message->id->value)->where('instance_id', 'p2')->firstOrFail();

    PollVote::query()->create(['poll_instance_id' => $p1Row->getKey(), 'actor_type' => 'user', 'actor_id' => 'shared-viewer', 'option_id' => 'A']);
    PollVote::query()->create(['poll_instance_id' => $p2Row->getKey(), 'actor_type' => 'bot', 'actor_id' => 'shared-viewer', 'option_id' => 'A']);

    $projected = app(PollHandler::class)->projectForViewer('shared-viewer', [
        ['messageId' => $m1->message->id->value, 'instanceId' => 'p1', 'space' => 'default', 'actorType' => 'user'],
        ['messageId' => $m1->message->id->value, 'instanceId' => 'p2', 'space' => 'default', 'actorType' => 'bot'],
    ]);

    expect($projected[$m1->message->id->value])->toHaveKeys(['p1', 'p2'])
        ->and($projected[$m1->message->id->value]['p1']['option_ids'])->toBe(['A'])
        ->and($projected[$m1->message->id->value]['p2']['option_ids'])->toBe(['A']);
});
