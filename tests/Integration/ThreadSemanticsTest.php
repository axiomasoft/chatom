<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Testkit\PipelineTesting;
use Chatom\Tests\Fixtures\Spaces\ThreadedDefaultSpace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * Thread semantics (O1.4): a parent needs threads on the channel type AND the space; the stored thread root is the
 * parent's root, or the parent itself when it is top-level; reply_to is independent of threads; an edit never
 * moves a message to another thread.
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    ChatomConfig::set('chatom.default_space', ThreadedDefaultSpace::class);
});

function threadSender(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return '5d6c1b8e-3f0a-7c21-9e44-0a1b2c3d4e5f';
        }

        public function getChatomName(): string
        {
            return 'Threader';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function threadChannel(string $type = 'team'): Channel
{
    $channel = Channel::query()->create([
        'type' => $type,
        'created_by_type' => 'user', 'created_by_id' => threadSender()->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'actor_type' => 'user', 'actor_id' => threadSender()->getChatomId(),
        'channel_role' => MemberRole::Owner,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    return $channel;
}

function threadSend(Channel $channel, string $body, ?string $parent = null, ?string $replyTo = null): Message
{
    return app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: threadSender(),
        body: $body,
        replyToId: $replyTo,
        parentId: $parent,
    ));
}

function threadRow(Message $message): object
{
    return DB::table('chatom_messages')->where('id', $message->getKey())->first(['parent_id', 'thread_root_id', 'reply_to_id']);
}

function threadRejection(Closure $send): string
{
    try {
        $send();
    } catch (MessageRejectedException $exception) {
        return $exception->reason();
    }

    throw new RuntimeException('Expected the send to be rejected.');
}

it('stores no thread root on a top-level message', function (): void {
    $message = threadSend(threadChannel(), 'top');

    expect(threadRow($message)->parent_id)->toBeNull()
        ->and(threadRow($message)->thread_root_id)->toBeNull();
});

it('roots a reply at its top-level parent and a nested reply at the same root', function (): void {
    $channel = threadChannel();
    $root = threadSend($channel, 'root');
    $reply = threadSend($channel, 'reply', parent: (string) $root->getKey());
    $nested = threadSend($channel, 'nested', parent: (string) $reply->getKey());

    expect((string) threadRow($reply)->parent_id)->toBe((string) $root->getKey())
        ->and((string) threadRow($reply)->thread_root_id)->toBe((string) $root->getKey())
        ->and((string) threadRow($nested)->parent_id)->toBe((string) $reply->getKey())
        ->and((string) threadRow($nested)->thread_root_id)->toBe((string) $root->getKey());
});

it('keeps reply_to independent of threads', function (): void {
    $flat = threadChannel('messaging');
    $target = threadSend($flat, 'target');
    $quoted = threadSend($flat, 'quote', replyTo: (string) $target->getKey());

    $threaded = threadChannel();
    $root = threadSend($threaded, 'root');
    $other = threadSend($threaded, 'other');
    $reply = threadSend($threaded, 'reply', parent: (string) $root->getKey(), replyTo: (string) $other->getKey());

    expect((string) threadRow($quoted)->reply_to_id)->toBe((string) $target->getKey())
        ->and(threadRow($quoted)->thread_root_id)->toBeNull()
        ->and((string) threadRow($reply)->reply_to_id)->toBe((string) $other->getKey())
        ->and((string) threadRow($reply)->thread_root_id)->toBe((string) $root->getKey());
});

it('rejects a parent with threads_disabled when the channel type has no threads', function (): void {
    $channel = threadChannel('messaging');
    $root = threadSend($channel, 'root');

    expect(threadRejection(fn () => threadSend($channel, 'reply', parent: (string) $root->getKey())))->toBe('threads_disabled')
        ->and(Message::query()->count())->toBe(1);
});

it('rejects a parent with threads_disabled when the space has no threads', function (): void {
    ChatomConfig::set('chatom.default_space', null);
    $channel = threadChannel();
    $root = threadSend($channel, 'root');

    expect(threadRejection(fn () => threadSend($channel, 'reply', parent: (string) $root->getKey())))->toBe('threads_disabled')
        ->and(Message::query()->count())->toBe(1);
});

it('answers threads_disabled before it looks the parent up', function (): void {
    $channel = threadChannel('messaging');

    expect(threadRejection(fn () => threadSend($channel, 'reply', parent: '0192f3a4-5b6c-7d8e-9f01-23456789abcd')))->toBe('threads_disabled');
});

it('rejects a missing or foreign parent with parent_invalid', function (): void {
    $channel = threadChannel();
    $foreign = threadSend(threadChannel(), 'elsewhere');

    expect(threadRejection(fn () => threadSend($channel, 'reply', parent: '0192f3a4-5b6c-7d8e-9f01-23456789abcd')))->toBe('parent_invalid')
        ->and(threadRejection(fn () => threadSend($channel, 'reply', parent: (string) $foreign->getKey())))->toBe('parent_invalid')
        ->and(threadRejection(fn () => threadSend($channel, 'reply', parent: 'not-a-key')))->toBe('parent_invalid')
        ->and(Message::query()->where('channel_id', $channel->getKey())->count())->toBe(0);
});

it('keeps the root of a thread whose ancestors are soft-deleted', function (): void {
    $channel = threadChannel();
    $root = threadSend($channel, 'root');
    $reply = threadSend($channel, 'reply', parent: (string) $root->getKey());
    $root->delete();
    $reply->delete();

    $onDeletedRoot = threadSend($channel, 'on deleted root', parent: (string) $root->getKey());
    $onDeletedReply = threadSend($channel, 'on deleted reply', parent: (string) $reply->getKey());

    expect((string) threadRow($onDeletedRoot)->thread_root_id)->toBe((string) $root->getKey())
        ->and((string) threadRow($onDeletedReply)->thread_root_id)->toBe((string) $root->getKey());
});

it('derives the root through a reply stored before roots were written', function (): void {
    $channel = threadChannel();
    $root = threadSend($channel, 'root');
    $legacy = threadSend($channel, 'legacy reply', parent: (string) $root->getKey());
    DB::table('chatom_messages')->where('id', $legacy->getKey())->update(['thread_root_id' => null]);

    $child = threadSend($channel, 'child', parent: (string) $legacy->getKey());

    expect((string) threadRow($child)->thread_root_id)->toBe((string) $root->getKey());
});

it('ignores a thread root a caller puts on the command', function (): void {
    $channel = threadChannel();
    $root = threadSend($channel, 'root');
    $decoy = threadSend($channel, 'decoy');

    $top = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: threadSender(), body: 'top', threadRootId: (string) $decoy->getKey(),
    ));
    $reply = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(), sender: threadSender(), body: 'reply',
        parentId: (string) $root->getKey(), threadRootId: (string) $decoy->getKey(),
    ));

    expect(threadRow($top)->thread_root_id)->toBeNull()
        ->and((string) threadRow($reply)->thread_root_id)->toBe((string) $root->getKey());
});

it('refuses a send stage that rebuilds a reply without its thread root', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.rebuild-send')->for('message.send')->in(Phase::Validate)->after('core.validate-references')->handledBy(RebuildSendStage::class));
    ChatomConfig::override([]);
    $channel = threadChannel();
    $root = threadSend($channel, 'root');

    expect(fn () => threadSend($channel, 'reply', parent: (string) $root->getKey()))
        ->toThrow(PipelineViolationException::class, 'lost the thread root of a reply')
        ->and(Message::query()->count())->toBe(1);
});

it('keeps parent and root when a reply is edited', function (): void {
    $channel = threadChannel();
    $root = threadSend($channel, 'root');
    $reply = threadSend($channel, 'reply', parent: (string) $root->getKey());

    $edited = app(MessageService::class)->edit($reply, EditMessageInput::forMessage($reply, body: 'reply, edited'), threadSender());

    expect($edited->body)->toBe('reply, edited')
        ->and((string) threadRow($reply)->parent_id)->toBe((string) $root->getKey())
        ->and((string) threadRow($reply)->thread_root_id)->toBe((string) $root->getKey());
});

it('refuses an edit stage that moves a message to another thread', function (): void {
    PipelineTesting::stage(app(), StageDefinition::make('test.rethread-edit')->for('message.edit')->in(Phase::Validate)->after('core.validate-edit')->handledBy(RethreadEditStage::class));
    ChatomConfig::override([]);
    $channel = threadChannel();
    $root = threadSend($channel, 'root');
    $other = threadSend($channel, 'other');
    $reply = threadSend($channel, 'reply', parent: (string) $root->getKey());
    RethreadEditStage::$target = (string) $other->getKey();

    expect(fn () => app(MessageService::class)->edit($reply, EditMessageInput::forMessage($reply, body: 'moved'), threadSender()))
        ->toThrow(PipelineViolationException::class, 'parent_id and thread_root_id are immutable');

    expect((string) threadRow($reply)->parent_id)->toBe((string) $root->getKey())
        ->and((string) threadRow($reply)->thread_root_id)->toBe((string) $root->getKey())
        ->and(DB::table('chatom_messages')->where('id', $reply->getKey())->value('body'))->toBe('reply');
});

/** Rebuilds the command field by field, as a careless normalizer would, dropping the derived thread root. */
final class RebuildSendStage implements Stage
{
    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof SendMessageInput);
        $context->replaceCommand(new SendMessageInput(
            channelId: $input->channelId, sender: $input->sender, body: $input->body, content: $input->content,
            space: $input->space, parentId: $input->parentId,
        ));
    }
}

final class RethreadEditStage implements Stage
{
    public static string $target = '';

    public function handle(OperationContext $context): void
    {
        $input = $context->command();
        assert($input instanceof EditMessageInput && $input->content !== null);
        $context->replaceCommand($input->normalized($input->content, $input->body, [
            ...$input->attributes,
            'parent_id' => self::$target,
            'thread_root_id' => self::$target,
        ]));
    }
}
