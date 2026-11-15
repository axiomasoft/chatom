<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Mentions\Models\Mention;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\LockedMessageMutation;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\InvalidPipelineException;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\CoreOperations;
use Chatom\Operations\Internal\Pipeline\OperationChain;
use Chatom\Operations\Internal\Pipeline\PipelineCompiler;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Testkit\PipelineTesting;
use Chatom\Tests\Fixtures\Spaces\ThreadedDefaultSpace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * The normalization barrier (O1.5, D3): a stage may normalize the payload of a command but never its identity (actor,
 * channel, target, receipt key, space), and the core validates the final payload after the last contributed stage of
 * Validate — no stage can run between or after core.validate-final-*. A plugin operation does not compile without a
 * Reauthorize stage of its own.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    ChatomConfig::set('chatom.default_space', ThreadedDefaultSpace::class);
    BarrierRewriteStage::$rewrite = null;
    BarrierMutateStage::$mutate = null;
});

function barrierActor(string $id): Actor
{
    return new class($id) implements Actor
    {
        public function __construct(private readonly string $id) {}

        public function getChatomId(): string
        {
            return $this->id;
        }

        public function getChatomName(): string
        {
            return 'Barrier '.$this->id;
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function barrierAlice(): Actor
{
    return barrierActor('3a1c5e7f-0b2d-7e41-8a63-c5d7e9f1a2b4');
}

function barrierMallory(): Actor
{
    return barrierActor('9f8e7d6c-5b4a-7392-8180-7f6e5d4c3b2a');
}

/** A team channel (threads on) where every given actor holds a seat. */
function barrierChannel(Actor ...$members): Channel
{
    $channel = Channel::query()->create(['type' => 'team', 'created_by_type' => 'user', 'created_by_id' => barrierAlice()->getChatomId()]);

    foreach ($members as $member) {
        ChannelMember::query()->create([
            'channel_id' => $channel->getKey(),
            'actor_type' => 'user', 'actor_id' => $member->getChatomId(),
            'channel_role' => MemberRole::Owner,
            'joined_at' => now(),
            'notifications' => true,
        ]);
    }

    return $channel;
}

function barrierSend(Channel $channel, string $body, ?string $parent = null, ?string $replyTo = null, ?string $clientKey = null): Message
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: barrierAlice(), body: $body, replyToId: $replyTo, parentId: $parent, clientMessageId: $clientKey,
    ));
}

/** Run a contributed Validate stage of message.send (or message.edit) that rewrites the command. */
function barrierRewrite(Closure $rewrite, string $operation = 'message.send', ?string $after = null): void
{
    $stage = StageDefinition::make('test.barrier-rewrite')->for($operation)->in(Phase::Validate)->handledBy(BarrierRewriteStage::class);
    PipelineTesting::stage(app(), $after === null ? $stage : $stage->after($after));
    ChatomConfig::override([]);
    BarrierRewriteStage::$rewrite = $rewrite;
}

/** @return array{messages: int, outbox: int} */
function barrierWrites(): array
{
    return ['messages' => Message::query()->withTrashed()->count(), 'outbox' => OutboxMessage::query()->count()];
}

/** @param  list<StageDefinition>  $contributed */
function barrierCompile(array $contributed, array $operations = [], array $owners = []): array
{
    try {
        (new PipelineCompiler)->compile([...CoreOperations::definitions(), ...$operations], $contributed, [], stageOwners: $owners);
    } catch (InvalidPipelineException $exception) {
        return $exception->problems();
    }

    return [];
}

it('refuses a normalized send that names another actor', function (): void {
    $channel = barrierChannel(barrierAlice(), barrierMallory());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => new SendMessageInput(
        channelId: $in->channelId, sender: barrierMallory(), body: $in->body, content: $in->content, space: $in->space,
    ));

    expect(fn () => barrierSend($channel, 'as alice'))->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [actor]')
        ->and(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
});

it('refuses a normalized send that targets another channel', function (): void {
    $channel = barrierChannel(barrierAlice());
    $other = barrierChannel(barrierAlice());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => new SendMessageInput(
        channelId: (string) $other->getKey(), sender: $in->sender, body: $in->body, content: $in->content, space: $in->space,
    ));

    expect(fn () => barrierSend($channel, 'here'))->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [channel]')
        ->and(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
});

it('refuses a normalized send that changes the receipt key', function (): void {
    $channel = barrierChannel(barrierAlice());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => new SendMessageInput(
        channelId: $in->channelId, sender: $in->sender, body: $in->body, content: $in->content, space: $in->space, clientMessageId: 'replayed-key',
    ));

    expect(fn () => barrierSend($channel, 'keyed', clientKey: 'own-key'))->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [receipt]')
        ->and(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
});

it('refuses a stage that changes the sender in place, before or after Reauthorize, also when it passes the command back', function (string $phase, bool $passBack): void {
    $channel = barrierChannel(barrierAlice(), barrierMallory());
    // An actor whose key a stage can change in place, as it can an Eloquent actor's.
    $sender = new MutableBarrierActor(barrierAlice()->getChatomId());
    $stage = StageDefinition::make('test.barrier-mutate')->for('message.send')->in(Phase::from($phase))->handledBy(BarrierMutateStage::class);
    PipelineTesting::stage(app(), $phase === 'reauthorize' ? $stage->after('core.reauthorize-sender') : $stage);
    ChatomConfig::override([]);
    BarrierMutateStage::$mutate = static function (OperationContext $context) use ($sender, $passBack): void {
        $sender->id = barrierMallory()->getChatomId();

        if ($passBack) {
            $context->replaceCommand($context->command());
        }
    };

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: $sender, body: 'mine')))
        ->toThrow(PipelineViolationException::class, $passBack ? 'changed the identity of the command [actor]' : 'altered the identity of the command in place [actor]')
        ->and(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
})->with([['validate', false], ['validate', true], ['reauthorize', false]]);

it('refuses a stage that retargets a locked row nested in a fact after Reauthorize', function (): void {
    $mine = barrierSend(barrierChannel(barrierAlice()), 'mine');
    $other = barrierSend(barrierChannel(barrierAlice()), 'other channel');
    PipelineTesting::stage(app(), StageDefinition::make('test.barrier-mutate')->for('message.delete')->in(Phase::Reauthorize)->after('core.reauthorize-delete')->handledBy(BarrierMutateStage::class));
    ChatomConfig::override([]);
    // The authorized message is A; the lock context's model is pointed at B of another channel.
    BarrierMutateStage::$mutate = static fn (OperationContext $context) => $context->get(LockedMessageMutation::class)->context->message?->setAttribute('id', $other->getKey());

    expect(fn () => app(MessageService::class)->delete($mine, barrierAlice(), DeleteScope::Everyone, (int) $mine->fresh()->revision))
        ->toThrow(PipelineViolationException::class, 'altered the fact ['.LockedMessageMutation::class.'] in place [context.message]')
        ->and(Message::query()->whereKey($other->getKey())->exists())->toBeTrue()
        ->and(Message::query()->whereKey($mine->getKey())->exists())->toBeTrue();
});

it('refuses a stage that moves a locked row to another key column or table with equal key values', function (Closure $retarget): void {
    $mine = barrierSend(barrierChannel(barrierAlice()), 'mine');
    // Another column holding the same value as the key, so the key value and the original key stay equal.
    Message::query()->whereKey($mine->getKey())->update(['client_message_id' => (string) $mine->getKey()]);
    PipelineTesting::stage(app(), StageDefinition::make('test.barrier-mutate')->for('message.delete')->in(Phase::Reauthorize)->after('core.reauthorize-delete')->handledBy(BarrierMutateStage::class));
    ChatomConfig::override([]);
    BarrierMutateStage::$mutate = static fn (OperationContext $context) => $retarget($context->get(LockedMessageMutation::class)->context->message);

    expect(fn () => app(MessageService::class)->delete($mine, barrierAlice(), DeleteScope::Everyone, (int) $mine->fresh()->revision))
        ->toThrow(PipelineViolationException::class, 'altered the fact ['.LockedMessageMutation::class.'] in place [context.message]')
        ->and(Message::query()->whereKey($mine->getKey())->exists())->toBeTrue();
})->with([
    // Equal values in another column: delete() would address WHERE client_message_id = <id>.
    'key column' => [static fn (Message $message) => $message->setKeyName('client_message_id')],
    'table' => [static fn (Message $message) => $message->setTable('chatom_messages_elsewhere')],
]);

it('accepts a normalization that keeps the identity with an equal actor object', function (): void {
    $channel = barrierChannel(barrierAlice());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => new SendMessageInput(
        channelId: $in->channelId, sender: barrierAlice(), body: $in->body, content: MessageDocument::fromPlainText('normalized'), space: $in->space,
    ));

    expect(barrierSend($channel, 'raw')->body)->toBe('normalized');
});

it('refuses a normalized edit that targets another message', function (): void {
    $channel = barrierChannel(barrierAlice());
    $mine = barrierSend($channel, 'mine');
    $other = barrierSend($channel, 'other');
    barrierRewrite(static fn (EditMessageInput $in): EditMessageInput => new EditMessageInput(
        body: $in->body, content: $in->content, expectedRevision: $in->expectedRevision, messageId: (string) $other->getKey(),
        channelId: $in->channelId, space: $in->space, actor: $in->actor, attributes: $in->attributes, stored: $in->stored,
    ), 'message.edit');

    expect(fn () => app(MessageService::class)->edit($mine, EditMessageInput::forMessage($mine, body: 'edited'), barrierAlice()))
        ->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [message]')
        ->and(DB::table('chatom_messages')->where('id', $other->getKey())->value('body'))->toBe('other');
});

it('refuses a normalized edit that brings its own stored document', function (): void {
    $channel = barrierChannel(barrierAlice());
    $mine = barrierSend($channel, 'mine');
    barrierRewrite(static fn (EditMessageInput $in): EditMessageInput => new EditMessageInput(
        body: $in->body, content: $in->content, expectedRevision: $in->expectedRevision, messageId: $in->messageId,
        channelId: $in->channelId, space: $in->space, actor: $in->actor, attributes: $in->attributes, stored: MessageDocument::fromPlainText('forged'),
    ), 'message.edit');

    expect(fn () => app(MessageService::class)->edit($mine, EditMessageInput::forMessage($mine, body: 'edited'), barrierAlice()))
        ->toThrow(PipelineViolationException::class, 'PIPELINE_IDENTITY_CHANGED changed the identity of the command [stored]')
        ->and(DB::table('chatom_messages')->where('id', $mine->getKey())->value('body'))->toBe('mine');
});

it('rejects a normalization that lengthens the document past the limit before the final checks', function (): void {
    $channel = barrierChannel(barrierAlice());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => $in->with(content: MessageDocument::fromPlainText(str_repeat('x', 4001))));

    expect(fn () => barrierSend($channel, 'short'))->toThrow(MessageRejectedException::class, 'message_too_long')
        ->and(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
});

it('rejects a normalization that injects an invalid node after the early content check', function (): void {
    $channel = barrierChannel(barrierAlice());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => $in->with(content: MessageDocument::fromArray(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
    ]])), after: 'core.validate-content');

    try {
        barrierSend($channel, 'clean');
        test()->fail('The injected node was persisted.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason()->code())->toBe('content_invalid:link_protocol_not_allowed:javascript');
    }

    expect(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
});

/** A one-paragraph document whose mention node names the given actor type and id. */
function barrierMentionDocument(string $type, string $id): MessageDocument
{
    return MessageDocument::fromArray(['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'hi '], ['type' => 'mention', 'attrs' => ['actorId' => $id, 'actorType' => $type]]]],
    ]]);
}

it('rejects a normalization that introduces a mention of an unregistered actor type after the mention parse', function (): void {
    $channel = barrierChannel(barrierAlice());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => $in->with(content: barrierMentionDocument('ghost', barrierMallory()->getChatomId())), after: 'core.parse-mentions');

    try {
        barrierSend($channel, 'clean');
        test()->fail('The unregistered mention was persisted.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason()->code())->toBe('content_invalid:mention_unknown_actor_type');
    }

    expect(barrierWrites())->toBe(['messages' => 0, 'outbox' => 0]);
});

it('stores the mentions of the final document, not the list parsed before a normalization', function (): void {
    $channel = barrierChannel(barrierAlice(), barrierMallory());
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => $in->with(content: barrierMentionDocument('user', barrierMallory()->getChatomId())), after: 'core.parse-mentions');

    $message = barrierSend($channel, 'no mention here');

    expect(Mention::query()->where('message_id', $message->getKey())->pluck('actor_id')->all())->toBe([barrierMallory()->getChatomId()]);
});

it('derives the thread root again after a stage plants a decoy root', function (): void {
    $channel = barrierChannel(barrierAlice());
    $root = barrierSend($channel, 'root');
    $decoy = barrierSend($channel, 'decoy');
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => $in->withThreadRoot((string) $decoy->getKey()), after: 'core.validate-references');

    $reply = barrierSend($channel, 'reply', parent: (string) $root->getKey());

    expect((string) DB::table('chatom_messages')->where('id', $reply->getKey())->value('thread_root_id'))->toBe((string) $root->getKey());
});

it('rejects a parent or reply target swapped to another channel after the early reference check', function (string $field, string $reason): void {
    $channel = barrierChannel(barrierAlice());
    $root = barrierSend($channel, 'root');
    $foreign = barrierSend(barrierChannel(barrierAlice()), 'elsewhere');
    barrierRewrite(static fn (SendMessageInput $in): SendMessageInput => new SendMessageInput(
        channelId: $in->channelId, sender: $in->sender, body: $in->body, content: $in->content, space: $in->space,
        replyToId: $field === 'reply_to' ? (string) $foreign->getKey() : $in->replyToId,
        parentId: $field === 'parent' ? (string) $foreign->getKey() : $in->parentId,
        threadRootId: $in->threadRootId, mentions: $in->mentions,
    ), after: 'core.validate-references');
    $before = barrierWrites();

    try {
        barrierSend($channel, 'reply', parent: (string) $root->getKey(), replyTo: (string) $root->getKey());
        test()->fail('The swapped reference was persisted.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason()->code())->toBe($reason);
    }

    expect(barrierWrites())->toBe($before);
})->with([['parent', 'parent_invalid'], ['reply_to', 'reply_to_invalid']]);

it('does not compile a stage after or between the final checks', function (string $anchor): void {
    $stage = StageDefinition::make('x.late')->for('message.send')->in(Phase::Validate)->after($anchor)->handledBy(BarrierRewriteStage::class);

    expect(barrierCompile([$stage]))->toContain("x.late: cannot run after [{$anchor}], which closes phase [validate]");
})->with(['core.validate-final-content', 'core.validate-final-length', 'core.validate-final-references', 'core.rate-limit']);

it('orders an unanchored or rate-limit-anchored stage before every final check', function (): void {
    $stages = [
        StageDefinition::make('x.free')->for('message.send')->in(Phase::Validate)->handledBy(BarrierRewriteStage::class),
        StageDefinition::make('x.before-limit')->for('message.send')->in(Phase::Validate)->before('core.rate-limit')->handledBy(BarrierRewriteStage::class),
    ];
    $ids = array_map(
        static fn (object $stage): string => $stage->id,
        (new PipelineCompiler)->compile(CoreOperations::definitions(), $stages, [])->get('message.send')->phase(Phase::Validate),
    );

    expect(array_slice($ids, -5))->toBe(['core.validate-final-content', 'core.validate-final-length', 'core.validate-final-references', 'core.validate-final-mentions', 'core.rate-limit'])
        ->and(array_search('x.free', $ids, true))->toBeLessThan(array_search('core.validate-final-content', $ids, true))
        ->and(array_search('x.before-limit', $ids, true))->toBeLessThan(array_search('core.validate-final-content', $ids, true));
});

it('does not compile a plugin operation without a reauthorize stage of its plugin', function (): void {
    $authorize = StageDefinition::make('ops.authorize')->for('ops.touch')->in(Phase::Authorize)->handledBy(BarrierRewriteStage::class);
    $persist = StageDefinition::make('ops.persist')->for('ops.touch')->in(Phase::Persist)->effects(Effects::Db)->handledBy(BarrierRewriteStage::class);
    $reauthorize = StageDefinition::make('ops.reauthorize')->for('ops.touch')->in(Phase::Reauthorize)->handledBy(BarrierRewriteStage::class);
    $operation = [OperationChain::forPlugin('ops.touch', 'test.ops', null)];
    $owners = ['ops.authorize' => 'test.ops', 'ops.persist' => 'test.ops', 'ops.reauthorize' => 'test.ops'];
    $unlocked = 'ops.touch: PLUGIN_OPERATION_UNLOCKED a plugin operation needs an unconditional [reauthorize] stage of its plugin';

    expect(barrierCompile([$authorize, $persist], $operation, $owners))->toBe([$unlocked])
        ->and(barrierCompile([$authorize, $persist, $reauthorize], $operation, ['ops.reauthorize' => 'test.other'] + $owners))->toBe([$unlocked])
        ->and(barrierCompile([$authorize, $persist, $reauthorize->onlyFor(space: 'site')], $operation, $owners))->toBe([$unlocked])
        ->and(barrierCompile([$authorize, $persist, $reauthorize], $operation, $owners))->toBe([]);
});

/** A contributed Validate stage whose rewrite of the command a test sets. */
final class BarrierRewriteStage implements Stage
{
    public static ?Closure $rewrite = null;

    public function handle(OperationContext $context): void
    {
        if (self::$rewrite instanceof Closure) {
            $context->replaceCommand((self::$rewrite)($context->command()));
        }
    }
}

/** A stage that runs a test closure against the live operation, to alter the command's objects in place. */
final class BarrierMutateStage implements Stage
{
    public static ?Closure $mutate = null;

    public function handle(OperationContext $context): void
    {
        if (self::$mutate instanceof Closure) {
            (self::$mutate)($context);
        }
    }
}

final class MutableBarrierActor implements Actor
{
    public function __construct(public string $id) {}

    public function getChatomId(): string
    {
        return $this->id;
    }

    public function getChatomName(): string
    {
        return 'Mutable '.$this->id;
    }

    public function getChatomAvatar(): ?string
    {
        return null;
    }
}
