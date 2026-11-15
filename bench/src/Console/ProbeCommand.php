<?php

declare(strict_types=1);

namespace Chatom\Bench\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Bench\Console\Concerns\ResolvesRun;
use Chatom\Bench\Dataset\Layout;
use Chatom\Bench\Dataset\Names;
use Chatom\Bench\Direct\ProbeOperation;
use Chatom\Bench\Results\Percentiles;
use Chatom\Bench\Results\Values;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\QueryChannels;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\MessageHistory;
use Chatom\Messages\Data\SendMessage;
use Chatom\ReadState\Contracts\ReadState;
use Chatom\ReadState\Data\MarkRead;
use Chatom\ReadState\Data\TotalUnread;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;

/**
 * `bench:probe`: single-process latency and statement count of one hot-path operation through the public contracts.
 * A before/after tool for a code change on one machine, not a load profile: one warm-up call, then N timed calls.
 */
final class ProbeCommand extends Command
{
    use ResolvesRun;

    protected $signature = 'bench:probe {operation : send|history|history_deep|channels|total_unread|read|join|create} {--tier=ci} {--iterations=}';

    protected $description = 'Time one hot-path operation on the seeded dataset (p50/p95, statements and database time per call)';

    public function handle(): int
    {
        $operation = ProbeOperation::tryFrom(Values::string($this->argument('operation')));

        if ($operation === null) {
            $this->components->error('Unknown operation; expected one of: '.implode(', ', array_column(ProbeOperation::cases(), 'value')));

            return self::FAILURE;
        }
        $iterations = $this->option('iterations') === null ? $operation->defaultIterations() : max(1, Values::integer($this->option('iterations')));
        $tier = $this->tier();
        $call = $this->operation($operation, new Layout($tier, $this->seedOf($tier)), 'probe-'.getmypid());
        $call(-1);

        $statements = 0;
        $databaseMs = 0.0;
        DB::listen(static function (QueryExecuted $query) use (&$statements, &$databaseMs): void {
            $statements++;

            if ($query->time !== null) {
                $databaseMs += $query->time;
            }
        });
        $samples = [];

        for ($i = 0; $i < $iterations; $i++) {
            $started = hrtime(true);
            $call($i);
            $samples[] = (hrtime(true) - $started) / 1e6;
        }

        $this->line(sprintf(
            '%s: n=%d p50=%.2fms p95=%.2fms statements=%.1f/op db=%.2fms/op',
            $operation->value,
            $iterations,
            Percentiles::of($samples, 50),
            Percentiles::of($samples, 95),
            $statements / $iterations,
            $databaseMs / $iterations,
        ));

        return self::SUCCESS;
    }

    /** @return Closure(int): void */
    private function operation(ProbeOperation $operation, Layout $layout, string $run): Closure
    {
        $hot = ChannelId::from($layout->channelId(Names::HOT_CHANNEL));
        $actor = ActorRef::of('user', $layout->actorId());

        return match ($operation) {
            ProbeOperation::Send => static function (int $i) use ($layout, $run): void {
                $channel = 2 + (($i + 1) % ($layout->tier->channels - 2));
                $sender = ActorRef::of('user', $layout->userId($layout->memberOf($channel)));
                resolve(Messages::class)->send(
                    SendMessage::text(ChannelId::from($layout->channelId($channel)), $sender, 'probe '.$i)->withClientMessageId($run.'-'.$i),
                );
            },
            ProbeOperation::History => static function () use ($hot): void {
                resolve(Messages::class)->history(new MessageHistory(channel: $hot, limit: 50));
            },
            ProbeOperation::HistoryDeep => static function () use ($hot, $layout): void {
                $middle = intdiv($layout->tier->hotMessages, 2);
                $cursor = new Cursor(['position' => $middle, 'id' => $layout->messageId(Names::HOT_CHANNEL, $middle)])->encode();
                resolve(Messages::class)->history(new MessageHistory(channel: $hot, cursor: $cursor, limit: 50));
            },
            ProbeOperation::Channels => static function () use ($actor): void {
                resolve(Channels::class)->query(new QueryChannels(viewer: $actor, limit: 50));
            },
            ProbeOperation::TotalUnread => static function () use ($actor): void {
                resolve(ReadState::class)->totalUnread(new TotalUnread(actor: $actor));
            },
            ProbeOperation::Read => static function () use ($hot, $actor): void {
                resolve(ReadState::class)->markRead(new MarkRead(channel: $hot, reader: $actor));
            },
            ProbeOperation::Join => static function (int $i) use ($layout, $actor, $run): void {
                resolve(Members::class)->add(new AddMember(
                    channel: ChannelId::from($layout->channelId(Names::ROSTER_CHANNEL)),
                    member: ActorRef::of('user', $run.'-'.$i),
                    actor: $actor,
                ));
            },
            ProbeOperation::Create => static function (int $i) use ($layout, $run): void {
                resolve(Channels::class)->create(new CreateChannel(
                    type: 'messaging',
                    createdBy: ActorRef::of('user', $layout->userId(0)),
                    name: $run.'-'.$i,
                    members: array_map(static fn (int $user): ActorRef => ActorRef::of('user', $layout->userId($user)), range(1, 50)),
                ));
            },
        };
    }
}
