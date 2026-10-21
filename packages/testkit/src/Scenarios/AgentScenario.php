<?php

declare(strict_types=1);

namespace Chatom\Testkit\Scenarios;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Agents\Contracts\AgentHandler;
use Chatom\Agents\Contracts\AgentReply;
use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Testing\AgentJob;
use Chatom\Agents\Testing\AgentJobs;
use Chatom\Agents\Triggers\ChannelTypeTrigger;
use Chatom\Agents\Triggers\CommandTrigger;
use Chatom\Agents\Triggers\DirectChannelTrigger;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Agents\Triggers\TextMentionTrigger;
use Chatom\Attributes\Spi;
use Chatom\Attributes\SpiKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Exceptions\NotAMemberException;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Plugins\Contracts\GraphView;
use Chatom\Plugins\Exceptions\InvalidPluginGraphException;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Enums\SignalName;
use Chatom\Testkit\Internal\Support\StoredValue;
use Chatom\Testkit\PackageTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;

/** The consumer fixture supplies actual users and bots tables with overlapping ids. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
abstract class AgentScenario extends PackageTestCase
{
    /** @return array{ActorRef, ActorRef, ActorRef} human, first bot, second bot */
    abstract protected function createActors(): array;

    #[Test]
    public function typed_members_reply_once_and_retry_without_new_messages(): void
    {
        [$human, $first, $second] = $this->createActors();
        self::assertSame($human->id, $first->id);
        self::assertFalse($human->equals($first));
        $directory = $this->application()->make(ActorDirectory::class);
        self::assertNotSame($directory->resolve($human)::class, $directory->resolve($first)::class);
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
        foreach ([$human, $first, $second] as $actor) {
            ChannelMember::query()->create([
                'channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
                'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
            ]);
        }
        $queue = $this->application()->make('queue');
        Queue::fake();
        $sent = $this->application()->make(Messages::class)->send($this->mention(ChannelId::from(StoredValue::string($channel->getKey())), $human, [$first, $second]));
        $body = $sent->message->body;
        self::assertSame('@'.$first.' @'.$second.' hello', $body);
        self::assertCount(2, $this->pushedAgentJobs());
        $jobs = $this->pushedAgentJobs();
        foreach ($jobs as $job) {
            self::assertInstanceOf(AgentJob::class, $job);
        }
        Queue::swap($queue);
        foreach ($jobs as $job) {
            self::assertInstanceOf(AgentJob::class, $job);
            $this->runAgentJob($job);
        }
        self::assertSame(3, Message::query()->toBase()->count());
        $replies = Message::query()->where('sender_type', $first->type)->get();
        self::assertCount(2, $replies);
        foreach ($replies as $reply) {
            self::assertSame('echo: '.$body, $reply->getAttribute('body'));
        }
        foreach ($jobs as $job) {
            self::assertInstanceOf(AgentJob::class, $job);
            $this->runAgentJob($job);
        }
        self::assertSame(3, Message::query()->toBase()->count());
        self::assertSame($sent->message->id->value, $jobs[0]->trigger->message->id->value);
    }

    /**
     * A message that mentions $actors with structured `mention` nodes (an ActorRef each), then says $text.
     *
     * @param  list<ActorRef>  $actors
     */
    protected function mention(ChannelId $channel, ActorRef $sender, array $actors, string $text = 'hello'): SendMessage
    {
        $inline = [];

        foreach ($actors as $actor) {
            $inline[] = ['type' => 'mention', 'attrs' => ['actorType' => $actor->type, 'actorId' => $actor->id, 'label' => '@'.$actor]];
            $inline[] = ['type' => 'text', 'text' => ' '];
        }
        $inline[] = ['type' => 'text', 'text' => $text];

        return new SendMessage(
            channel: $channel,
            sender: $sender,
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $inline]]]),
        );
    }

    /** @param list<ActorRef> $actors */
    protected function channel(array $actors, string $type = 'messaging'): ChannelId
    {
        $channel = Channel::query()->create(['type' => $type, 'created_by_type' => $actors[0]->type, 'created_by_id' => $actors[0]->id]);
        foreach ($actors as $actor) {
            ChannelMember::query()->create([
                'channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id,
                'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
            ]);
        }

        return ChannelId::from(StoredValue::string($channel->getKey()));
    }

    #[Test]
    public function a_direct_channel_triggers_without_a_mention(): void
    {
        [$human, $bot] = $this->createActors();
        ChatomConfig::override(['chatom.channel_types.direct' => ['grants' => ['member' => ['send_message', 'edit_own_message']]]]);
        $this->application()->bind(MentionTrigger::class, DirectChannelTrigger::class);
        $this->application()->make(Messages::class)->send(SendMessage::text($this->channel([$human, $bot], 'direct'), $human, 'hello'));
        self::assertSame(2, Message::query()->toBase()->count());
        self::assertSame('echo: hello', Message::query()->where('sender_type', 'bot')->firstOrFail()->getAttribute('body'));
    }

    #[Test]
    public function an_unmentioned_bot_stays_silent_and_a_mention_is_an_actor_ref_not_an_id_or_text(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $messages = $this->application()->make(Messages::class);
        // Text that looks like a mention of the bot is not one; nor is a mention of another actor, of the same id in
        // another actor type, of a longer id, or a legacy `userId` node (a user, whatever type the bot has).
        foreach (['hello', '@'.$bot, '@'.$bot.' please'] as $body) {
            $messages->send(SendMessage::text($channel, $human, $body));
        }
        $messages->send($this->mention($channel, $human, [$human]));
        $messages->send($this->mention($channel, $human, [ActorRef::of($bot->type, $bot->id.'0')]));
        $messages->send($this->mention($channel, $human, [ActorRef::of($bot->type, $bot->id.'-other')]));
        $messages->send(new SendMessage(
            channel: $channel,
            sender: $human,
            content: MessageDocument::fromArray(['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'mention', 'attrs' => ['userId' => $bot->id, 'label' => '@legacy']],
            ]]]]),
        ));
        self::assertSame([], $this->pushedAgentJobs());
        self::assertSame(7, Message::query()->toBase()->count());

        $messages->send($this->mention($channel, $human, [$bot]));
        self::assertCount(1, $this->pushedAgentJobs());
    }

    #[Test]
    public function a_text_mention_triggers_only_by_explicit_opt_in_and_only_as_a_whole_token(): void
    {
        [$human, $bot] = $this->createActors();
        $this->application()->bind(MentionTrigger::class, TextMentionTrigger::class);
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $messages = $this->application()->make(Messages::class);

        foreach (['hello', '@user:'.$human->id, '@'.$bot->type.':'.$bot->id.'0', '@'.$bot.'-other', 'mail@'.$bot, '`@'.$bot.'`', "```\n@".$bot."\n```", '> @'.$bot, '@'.$bot->id] as $body) {
            $messages->send(SendMessage::text($channel, $human, $body));
        }
        self::assertSame([], $this->pushedAgentJobs());

        $messages->send(SendMessage::text($channel, $human, 'hi @'.$bot.', please'));
        $messages->send(SendMessage::text($channel, $human, '@'.$bot));
        self::assertCount(2, $this->pushedAgentJobs());
    }

    #[Test]
    public function removing_membership_before_a_queued_reply_denies_the_send(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $job = ($this->pushedAgentJobs()[0] ?? null);
        self::assertInstanceOf(AgentJob::class, $job);
        ChannelMember::query()->where('actor_type', $bot->type)->where('actor_id', $bot->id)->delete();

        try {
            $this->runAgentJob($job);
            self::fail('Removed agent must not send.');
        } catch (NotAMemberException) {
            self::assertSame(1, Message::query()->toBase()->count());
        }
    }

    #[Test]
    public function a_rollback_does_not_enqueue_and_a_commit_does(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        DB::beginTransaction();
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        self::assertSame([], $this->pushedAgentJobs());
        DB::rollBack();
        self::assertSame([], $this->pushedAgentJobs());
        self::assertSame(0, Message::query()->toBase()->count());
        DB::beginTransaction();
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        self::assertSame([], $this->pushedAgentJobs());
        DB::commit();
        self::assertCount(1, $this->pushedAgentJobs());
    }

    #[Test]
    public function a_progressive_reply_revises_its_draft_and_replays_the_send(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $job = ($this->pushedAgentJobs()[0] ?? null);
        self::assertInstanceOf(AgentJob::class, $job);
        $handlerClass = $this->agentHandlerClass($bot->type);
        $this->application()->bind($handlerClass, static fn (): AgentHandler => new class implements AgentHandler
        {
            public function key(): string
            {
                return 'echo';
            }

            public function handle(AgentTrigger $trigger, AgentReply $reply): void
            {
                $id = $reply->draft('thinking');
                $reply->revise($id, 'finished');
                $reply->send('second');
            }
        });
        $this->runAgentJob($job);
        $draft = Message::query()->where('body', 'finished')->firstOrFail();
        self::assertSame(2, $draft->revision);
        self::assertSame(1, $draft->extra_data['chatom.agent.depth'] ?? null);
        $this->runAgentJob($job);
        self::assertSame(3, Message::query()->toBase()->count());
        self::assertSame(2, $draft->refresh()->revision);
    }

    #[Test]
    public function the_depth_limit_stops_a_job_and_records_a_metric(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $message = $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]))->message;
        $recorder = new class implements SignalRecorder
        {
            public int $stopped = 0;

            public function count(SignalName $signal, int $value, array $labels = []): void
            {
                if ($signal === SignalName::AgentsLoopStopped) {
                    $this->stopped += $value;
                }
            }

            public function gauge(SignalName $signal, float $value, array $labels = []): void {}

            public function trace(string $name, array $fields = []): void {}
        };
        $this->application()->instance(SignalRecorder::class, $recorder);
        $job = ($this->pushedAgentJobs()[0] ?? null);
        self::assertInstanceOf(AgentJob::class, $job);
        $trigger = new AgentTrigger($job->trigger->space, $channel, $message, $bot, 'messaging', 3);
        $this->runAgentJob(AgentJobs::make($trigger));
        self::assertSame(1, $recorder->stopped);
        self::assertSame(1, Message::query()->toBase()->count());
    }

    #[Test]
    public function trigger_policies_match_exact_channel_types_and_command_boundaries(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $job = ($this->pushedAgentJobs()[0] ?? null);
        self::assertInstanceOf(AgentJob::class, $job);
        $trigger = $job->trigger;
        self::assertTrue(new ChannelTypeTrigger('messaging')->shouldTrigger($trigger));
        self::assertFalse(new ChannelTypeTrigger('direct')->shouldTrigger($trigger));
        foreach (['/echo' => true, '/echo hello' => true, '/echoes' => false, 'x /echo' => false] as $body => $expected) {
            $message = $this->application()->make(Messages::class)->send(SendMessage::text($channel, $human, $body))->message;
            self::assertSame($expected, new CommandTrigger('/echo')->shouldTrigger(new AgentTrigger($trigger->space, $channel, $message, $bot)));
        }
    }

    #[Test]
    public function definitions_require_an_agent_provider_and_survive_the_cache_round_trip(): void
    {
        $pending = $this->artisan('chatom:optimize');
        self::assertInstanceOf(PendingCommand::class, $pending);
        self::assertSame(0, $pending->run());
        $graph = $this->application()->make(GraphView::class);
        self::assertArrayHasKey('bot', $graph->agents);
        $providers = ChatomConfig::actorProviders();

        try {
            ChatomConfig::override(['chatom.actors.providers' => []]);
            $this->application()->make(GraphView::class);
            self::fail('An agent definition requires an agent provider.');
        } catch (InvalidPluginGraphException $exception) {
            self::assertStringContainsString('AGENT_ACTOR_PROVIDER bot', $exception->getMessage());
        } finally {
            ChatomConfig::override(['chatom.actors.providers' => $providers]);
        }
    }

    #[Test]
    public function queue_serialization_preserves_the_original_trigger_on_retry(): void
    {
        [$human, $bot] = $this->createActors();
        Queue::fake();
        $channel = $this->channel([$human, $bot]);
        $this->application()->make(Messages::class)->send($this->mention($channel, $human, [$bot]));
        $original = ($this->pushedAgentJobs()[0] ?? null);
        self::assertInstanceOf(AgentJob::class, $original);
        $restored = unserialize(serialize($original));
        self::assertInstanceOf(AgentJob::class, $restored);
        self::assertSame($original->uniqueId(), $restored->uniqueId());
        self::assertSame($original->trigger->invocationKey(), $restored->uniqueId());
        self::assertTrue(get_object_vars($restored)['afterCommit']);
        $handlerClass = $this->agentHandlerClass($bot->type);
        $inner = $this->application()->make($handlerClass);
        self::assertInstanceOf(AgentHandler::class, $inner);
        $handler = new class($inner) implements AgentHandler
        {
            /** @var list<string> */
            public array $keys = [];

            public function __construct(private readonly AgentHandler $inner) {}

            public function key(): string
            {
                return $this->inner->key();
            }

            public function handle(AgentTrigger $trigger, AgentReply $reply): void
            {
                $this->keys[] = $trigger->invocationKey();
                $this->inner->handle($trigger, $reply);
            }
        };
        $this->application()->instance($handlerClass, $handler);
        $this->runAgentJob($restored);
        $this->runAgentJob($restored);
        self::assertSame([$original->trigger->invocationKey(), $original->trigger->invocationKey()], $handler->keys);
        self::assertSame(2, Message::query()->toBase()->count());
    }

    private function runAgentJob(AgentJob $job): void
    {
        $handler = [$job, 'handle'];
        self::assertIsCallable($handler);
        $this->application()->call($handler);
    }

    /**
     * @phpstan-impure
     *
     * @return list<AgentJob>
     */
    private function pushedAgentJobs(): array
    {
        $fake = Queue::getFacadeRoot();
        self::assertInstanceOf(QueueFake::class, $fake);
        $jobs = [];
        foreach ($fake->pushedJobs() as $pushed) {
            self::assertIsArray($pushed);
            foreach ($pushed as $entry) {
                self::assertIsArray($entry);
                $job = $entry['job'] ?? null;

                if ($job instanceof AgentJob) {
                    $jobs[] = $job;
                }
            }
        }

        return $jobs;
    }

    /** @return class-string<AgentHandler> */
    private function agentHandlerClass(string $actorType): string
    {
        return $this->application()->make(GraphView::class)->agents[$actorType]->handler;
    }
}
