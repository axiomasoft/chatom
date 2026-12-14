<?php

declare(strict_types=1);

namespace Chatom\Tests\Feature\Agents;

use Acme\EchoBot\Tests\Support\AllowBotServiceProvider;
use Acme\EchoBot\Tests\Support\EchoFixture;
use Chatom\Agents\Triggers\MentionTrigger;
use Chatom\Agents\Triggers\TextMentionTrigger;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Models\Channel;
use Chatom\ChatomServiceProvider;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Models\Message;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\Services\RecordingSignalRecorder;
use Chatom\Testkit\PackageTestCase;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__.'/Support/AgentFixtures.php';

final class AgentCycleTest extends PackageTestCase
{
    use EchoFixture;

    protected function chatomProviders(): array
    {
        return [ChatomServiceProvider::class, AllowBotServiceProvider::class];
    }

    #[Test]
    public function a_structured_mention_does_not_cascade_through_the_plain_text_of_a_reply(): void
    {
        [$human, $first, $second] = $this->createActors();
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
        foreach ([$human, $first, $second] as $actor) {
            ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id, 'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
        }
        $this->app->make(Messages::class)->send(SendMessage::text(ChannelId::from($channel->getKey()), $human, '@'.$first.' @'.$second));
        $this->artisan('chatom:relay', ['--central' => true, '--limit' => 50])->assertSuccessful();

        self::assertSame(1, Message::query()->count());
    }

    #[Test]
    public function an_explicit_origin_allowlist_still_stops_at_the_depth_bound(): void
    {
        // Agents answer in plain text, so only the text opt-in lets one reply summon another: a structured mention
        // never travels through a reply, which is why this loop needs TextMentionTrigger.
        $this->app->bind(MentionTrigger::class, TextMentionTrigger::class);
        [$human, $first, $second] = $this->createActors();
        $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => $human->type, 'created_by_id' => $human->id]);
        foreach ([$human, $first, $second] as $actor) {
            ChannelMember::query()->create(['channel_id' => $channel->getKey(), 'actor_type' => $actor->type, 'actor_id' => $actor->id, 'channel_role' => 'member', 'joined_at' => now(), 'notifications' => true]);
        }
        $recorder = new RecordingSignalRecorder;
        $this->app->instance(SignalRecorder::class, $recorder);
        $this->app->make(Messages::class)->send(SendMessage::text(ChannelId::from($channel->getKey()), $human, '@'.$first.' @'.$second));
        $this->artisan('chatom:relay', ['--central' => true, '--limit' => 50])->assertSuccessful();
        $this->artisan('chatom:relay', ['--central' => true, '--limit' => 50])->assertSuccessful();
        self::assertSame(7, Message::query()->count());
        self::assertSame(4, Message::query()->get()->filter(fn (Message $message): bool => ($message->getAttribute('extra_data')['chatom.agent.depth'] ?? null) === 2)->count());
        $stops = array_filter($recorder->events(), static fn (array $event): bool => ($event['signal'] ?? '') === 'agents.loop_stopped');
        self::assertCount(8, $stops);
    }
}
