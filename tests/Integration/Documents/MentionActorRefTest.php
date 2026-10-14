<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\PlainTextRenderer;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * A mention names an ActorRef (D7, F16): `actorType` and `actorId` in new documents; a node stored with `userId` alone is
 * read as a mention of a `user` — the historical meaning, whatever default type a host configures — and is never rewritten.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
});

function mentionDoc(array ...$attrs): MessageDocument
{
    return MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => array_map(
        static fn (array $node): array => ['type' => 'mention', 'attrs' => $node],
        $attrs,
    )]]]);
}

function mentionSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return '5d6c1b8e-3f0a-7c21-9e44-0a1b2c3d4e5f';
        }

        public function getChatomName(): string
        {
            return 'Mentioner';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function mentionChannel(): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => mentionSender()->getChatomId()]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => mentionSender()->getChatomId(),
        'channel_role' => MemberRole::Owner, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $channel;
}

function mentionSend(Channel $channel, MessageDocument $content): object
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: mentionSender(), body: '', content: $content,
    ));
}

it('reads a canonical node as an ActorRef and keeps the same id of two actor types apart', function (): void {
    $document = mentionDoc(
        ['actorType' => 'bot', 'actorId' => '7', 'label' => '@helper'],
        ['actorType' => 'user', 'actorId' => '7'],
        ['actorType' => 'bot', 'actorId' => '7'],
    );

    expect(array_map('strval', $document->mentions()))->toBe(['bot:7', 'user:7']);
});

it('reads a legacy userId node as a user unless it carries an explicit type: the historical meaning, not a configured default', function (): void {
    $document = mentionDoc(['userId' => '42'], ['userId' => '43', 'actorType' => 'bot'], ['userId' => 44]);

    expect(array_map('strval', $document->mentions()))->toBe(['user:42', 'bot:43', 'user:44']);
});

it('skips a node without a usable target when reading and rejects it when writing', function (): void {
    foreach ([
        ['actorId' => '7'],
        ['actorType' => 'bot'],
        ['actorType' => 'Bot', 'actorId' => '7'],
        ['actorType' => 'bot', 'actorId' => str_repeat('x', 65)],
        ['actorType' => 'bot', 'actorId' => '7', 'userId' => '8'],
        [],
    ] as $attrs) {
        expect(mentionDoc($attrs)->mentions())->toBe([]);
        expect(fn () => mentionSend(mentionChannel(), mentionDoc($attrs)))->toThrow(MessageRejectedException::class);
    }
});

it('stores a legacy node exactly as it was sent and persists its mention as a user', function (): void {
    $channel = mentionChannel();
    $message = mentionSend($channel, mentionDoc(['userId' => mentionSender()->getChatomId(), 'label' => '@me']));

    $stored = json_decode((string) DB::table('chatom_messages')->where('id', $message->getKey())->value('content'), true, flags: JSON_THROW_ON_ERROR);
    $attrs = $stored['content'][0]['content'][0]['attrs'];

    // MySQL JSON columns reorder object keys: compare the attrs as a set, not by key order.
    expect($attrs)->toEqual(['userId' => mentionSender()->getChatomId(), 'label' => '@me'])
        ->and(Mention::query()->where('message_id', $message->getKey())->get()->map(
            static fn (Mention $mention): string => $mention->actor_type.':'.$mention->actor_id,
        )->all())->toBe(['user:'.mentionSender()->getChatomId()]);
});

it('renders a mention without a label as the id of its actor, canonical or legacy', function (): void {
    $renderer = app(PlainTextRenderer::class);

    expect($renderer->render(mentionDoc(['actorType' => 'bot', 'actorId' => '7'])))->toBe('@7')
        ->and($renderer->render(mentionDoc(['userId' => '9'])))->toBe('@9')
        ->and($renderer->render(mentionDoc(['actorType' => 'bot', 'actorId' => '7', 'label' => '@helper'])))->toBe('@helper');
});

it('names the mentioned actor of the legacy and canonical nodes in the same ActorRef', function (): void {
    expect(mentionDoc(['userId' => '5'])->mentions()[0]->equals(ActorRef::of('user', '5')))->toBeTrue()
        ->and(mentionDoc(['actorType' => 'user', 'actorId' => '5'])->mentions()[0]->equals(ActorRef::of('user', '5')))->toBeTrue();
});
