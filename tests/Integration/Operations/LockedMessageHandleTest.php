<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Authorization\Data\AuthorizedChannel;
use Chatom\Authorization\Data\LockedChannel;
use Chatom\Authorization\Enums\ChannelAccessIntent;
use Chatom\Authorization\Exceptions\ActionNotAllowedException;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\Channels\Exceptions\ChannelArchivedException;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Messages\Contracts\MessageTransitionsV2;
use Chatom\Messages\Data\LockedMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\TransitionMessageStatus;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Exceptions\MessageTransitionException;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Pipeline\SentMessageRow;
use Chatom\Messages\Internal\Reads\TransactionEpochs;
use Chatom\Messages\Pipeline\CompletedMessage;
use Chatom\Messages\Pipeline\PersistedMessage;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Internal\Pipeline\Facts\OutboxIntents;
use Chatom\Operations\Internal\Pipeline\OperationRunner;
use Chatom\Operations\Internal\Pipeline\OperationStarts;
use Chatom\Operations\Internal\ReceiptChannelReads;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\SpaceRegistry;
use Chatom\Spaces\Space;
use Chatom\Testkit\SchemaFixtures;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Fixtures\Composition\PortRows;
use Chatom\Tests\Fixtures\Operations\HandleOperation;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(DatabaseMigrations::class);

it('refuses deserializing operation authority handles', function (string $class): void {
    $payload = 'O:'.strlen($class).':"'.$class.'":0:{}';

    expect(fn () => unserialize($payload))->toThrow(LogicException::class);
})->with([LockedChannel::class, AuthorizedChannel::class, LockedMessage::class, MessageReadLockScope::class]);

it('keeps receipt frames local to their scope and unwinds them after failure', function (): void {
    HandleOperation::run(['reauthorize' => function ($context): void {
        $reads = app(ReceiptChannelReads::class);
        $other = new ReceiptChannelReads(app(TransactionEpochs::class));

        expect($reads->applies($context->space(), $context->actor()))->toBeFalse();
        expect(fn () => $reads->run($context, function () use ($reads, $other, $context): void {
            expect($reads->applies($context->space(), $context->actor()))->toBeTrue()
                ->and($other->applies($context->space(), $context->actor()))->toBeFalse();

            throw new LogicException('unwind receipt frame');
        }))->toThrow(LogicException::class, 'unwind receipt frame');
        expect($reads->applies($context->space(), $context->actor()))->toBeFalse();
    }]);
});

it('rejects independent transaction scopes during Validate of an operation inside a host transaction', function (): void {
    $channel = PortRows::channel();
    DB::transaction(function () use ($channel): void {
        $scope = app(MessageReadLocks::class)->forTransaction(SpaceId::from('default'), [ChannelId::from($channel->getKey())]);
        HandleOperation::run(['validate' => function ($context) use ($channel, $scope): void {
            expect(fn () => app(MessageReadLocks::class)->forTransaction($context->space(), [ChannelId::from($channel->getKey())]))->toThrow(LogicException::class, 'fromOperation')
                ->and(fn () => app(MessageReadLocks::class)->assertValid($scope, $context->space(), [ChannelId::from($channel->getKey())]))->toThrow(LogicException::class);
        }]);
        app(MessageReadLocks::class)->assertValid($scope, SpaceId::from('default'), [ChannelId::from($channel->getKey())]);
    });
});

it('publishes immutable persisted and completed facts beside legacy host facts and restores them on receipt replay', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel);
    $actor = app(ActorDirectory::class)->resolve(PortRows::viewer());
    $command = new SendMessageInput($channel->getKey(), $actor, 'immutable', clientMessageId: (string) Str::uuid());
    $starts = app(OperationStarts::class);
    $space = app(SpaceRegistry::class)->get('default');
    $runner = app(OperationRunner::class);
    $first = $runner->run($starts->for('message.send', $space, $actor, $command));
    $persisted = $first->get(PersistedMessage::class);
    $completed = $first->get(CompletedMessage::class);
    $row = $first->get(SentMessageRow::class)->message;
    $row->body = 'host-local mutation';
    expect($persisted->message->body)->toBe('immutable')->and($completed->message->body)->toBe('immutable')
        ->and($persisted->message->id)->toEqual($completed->message->id)
        ->and(fn () => $first->put($persisted))->toThrow(PipelineViolationException::class, 'overwrote');
    $replayed = $runner->run($starts->for('message.send', $space, $actor, $command));
    expect($replayed->get(PersistedMessage::class)->message->id)->toEqual($persisted->message->id)
        ->and($replayed->get(CompletedMessage::class)->message->body)->toBe('immutable')
        ->and($replayed->has(OutboxIntents::class))->toBeFalse();
});

it('acquires each channel separately in canonical order regardless of optimizer row order', function (): void {
    $channels = [PortRows::channel(), PortRows::channel(), PortRows::channel()];
    $ids = array_map(fn ($channel) => ChannelId::from($channel->getKey()), $channels);
    $expected = array_map(fn ($id) => $id->value, $ids);
    sort($expected, SORT_STRING);
    DB::transaction(function () use ($ids, $expected): void {
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(MessageReadLocks::class)->forTransaction(SpaceId::from('default'), array_reverse($ids));
        $queries = DB::getQueryLog();
        expect($queries)->toHaveCount(3);
        foreach ($queries as $index => $query) {
            expect($query['bindings'])->toBe([$expected[$index]])
                ->and(strtolower($query['query']))->not->toContain(' in ');
        }
    });
});

it('binds channel seat message authority and typed revision updates to one dispatcher transaction', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel, role: 'moderator');
    $message = PortRows::message($channel);
    $message->update(['revision' => 1]);
    $access = app(ChannelAccess::class);
    $transitions = app(MessageTransitionsV2::class);
    $scope = $locked = $authorized = $target = null;
    $context = null;
    $proof = [];
    $proofObservations = [];
    HandleOperation::run([
        'lock' => function ($ctx) use ($access, $transitions, $channel, $message, &$locked, &$target, &$context, &$proof): void {
            $context = $ctx;
            DB::enableQueryLog();
            DB::flushQueryLog();
            $locked = $access->lock($ctx, ChannelId::from($channel->getKey()));
            $target = $transitions->lock($ctx, $locked, MessageId::from($message->getKey()));
            $queries = DB::getQueryLog();
            expect($queries[0]['query'])->toContain('channels')
                ->and($queries[1]['query'])->toContain('members')
                ->and($queries[2]['query'])->toContain('messages');
            $locks = array_slice($queries, 0, 3);
            $proof['lock_enforced'] = DB::connection()->getDriverName() === 'sqlite'
                || array_all($locks, static fn (array $query): bool => str_ends_with(strtolower($query['query']), ' for update'));
            expect($proof['lock_enforced'])->toBeTrue();
            $proof['lock_queries'] = array_map(static fn (array $query): string => str_replace(['"', '`', ' for update'], '', strtolower($query['query'])), $locks);
        },
        'reauthorize' => function ($ctx) use ($access, &$locked, &$authorized): void {
            $authorized = $access->reauthorize($ctx, $locked, ChannelAction::DeleteAnyMessage, ChannelAccessIntent::Write);
        },
        'persist' => function ($ctx) use ($transitions, &$target, &$authorized, &$locked, &$scope, &$proof, &$proofObservations): void {
            $scope = app(MessageReadLocks::class)->fromOperation($ctx, [$locked]);
            expect(ConformanceProofControl::observeException(fn () => app(MessageReadLocks::class)->forTransaction($ctx->space(), [$locked->snapshot->id]), $proofObservations, 'second-scope'))->toThrow(LogicException::class, 'fromOperation');
            $result = $transitions->transition($ctx, $authorized, $target, new TransitionMessageStatus($target->snapshot->id, 1, MessageStatus::Hidden));
            expect($result->changed)->toBeTrue()->and($result->revision)->toBe(2)->and($result->previousStatus)->toBe(MessageStatus::Sent);
            $proof['transition'] = ['changed' => $result->changed, 'revision' => $result->revision, 'previous_status' => $result->previousStatus->value];
            expect(ConformanceProofControl::observeException(fn () => $transitions->transition($ctx, $authorized, $target, new TransitionMessageStatus($target->snapshot->id, 1, MessageStatus::Sent)), $proofObservations, 'stale-revision'))->toThrow(MessageTransitionException::class, 'revision');
        },
    ]);
    expect($message->fresh()->status)->toBe(MessageStatus::Hidden)
        ->and(fn () => serialize($locked))->toThrow(LogicException::class)
        ->and(fn () => serialize($target))->toThrow(LogicException::class)
        ->and(fn () => serialize($authorized))->toThrow(LogicException::class)
        ->and(fn () => clone $locked)->toThrow(Error::class)
        ->and(fn () => unserialize('O:'.strlen(LockedChannel::class).':"'.LockedChannel::class.'":0:{}'))->toThrow(LogicException::class)
        ->and(ConformanceProofControl::observeException(fn () => app(MessageReadLocks::class)->assertValid($scope, SpaceId::from('default'), [ChannelId::from($channel->getKey())]), $proofObservations, 'expired-scope'))->toThrow(LogicException::class);
    HandleOperation::run(['persist' => function ($ctx) use ($transitions, $authorized, $target, &$proofObservations): void {
        expect(ConformanceProofControl::observeException(fn () => $transitions->transition($ctx, $authorized, $target, new TransitionMessageStatus($target->snapshot->id, 2, MessageStatus::Sent)), $proofObservations, 'stale-handle'))->toThrow(LogicException::class);
    }]);
    ConformanceProofControl::verify('tests/Integration/Operations/LockedMessageHandleTest.php::binds channel seat message authority and typed revision updates to one dispatcher transaction', 'locked-message-handle/v1', [
        ...$proof, 'final_status' => $message->fresh()->status->value, 'final_revision' => $message->fresh()->revision,
        'rejections' => $proofObservations,
        'outcome' => $message->fresh()->status === MessageStatus::Hidden && ! in_array(null, $proofObservations, true) ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('rejects forged and rolled back channel handles before issuing read authority', function (): void {
    $channel = PortRows::channel();
    HandleOperation::run(['lock' => function ($ctx) use ($channel): void {
        $locks = app(MessageReadLocks::class);
        $forged = (new ReflectionClass(LockedChannel::class))->newInstanceWithoutConstructor();
        expect(fn () => $locks->fromOperation($ctx, [$forged]))->toThrow(LogicException::class, 'Unknown');
        DB::beginTransaction();
        $rolled = app(ChannelAccess::class)->lock($ctx, ChannelId::from($channel->getKey()));
        DB::rollBack();
        DB::beginTransaction();
        expect(fn () => $locks->fromOperation($ctx, [$rolled]))->toThrow(LogicException::class, 'Stale');
        DB::rollBack();
    }]);
});

it('rejects parent handles in a nested operation and preserves only the still-live parent scope', function (): void {
    $channel = PortRows::channel();
    HandleOperation::run(['lock' => function ($context) use ($channel): void {
        $held = app(ChannelAccess::class)->lock($context, ChannelId::from($channel->getKey()));
        $scope = app(MessageReadLocks::class)->fromOperation($context, [$held]);
        HandleOperation::run(['lock' => function ($nested) use ($held, $scope): void {
            expect(fn () => app(MessageReadLocks::class)->fromOperation($nested, [$held]))->toThrow(LogicException::class, 'Foreign')
                ->and(fn () => app(MessageReadLocks::class)->assertValid($scope, $nested->space(), [$held->snapshot->id]))->toThrow(LogicException::class, 'Foreign');
        }]);
        app(MessageReadLocks::class)->assertValid($scope, $context->space(), [$held->snapshot->id]);
        expect(app(MessageReadLocks::class)->channelSnapshots($scope)[0]->id)->toEqual($held->snapshot->id);
    }]);
});

it('invalidates a failed deadlock attempt and allows only fresh handles on retry', function (): void {
    $channel = PortRows::channel();
    $old = null;
    expect(fn () => HandleOperation::run([
        'lock' => function ($context) use ($channel, &$old): void {
            $old = app(ChannelAccess::class)->lock($context, ChannelId::from($channel->getKey()));
        },
        'persist' => fn () => throw new DeadlockException('deadlock victim'),
    ]))->toThrow(DeadlockException::class);
    HandleOperation::run(['lock' => function ($context) use ($channel, &$old): void {
        expect(fn () => app(MessageReadLocks::class)->fromOperation($context, [$old]))->toThrow(LogicException::class);
        $fresh = app(ChannelAccess::class)->lock($context, ChannelId::from($channel->getKey()));
        app(MessageReadLocks::class)->fromOperation($context, [$fresh]);
        expect($fresh)->not->toBe($old);
    }]);
});

it('refuses forged authorization and rollback-invalidated reauthorization before message SQL', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel, role: 'moderator');
    $message = PortRows::message($channel);
    $message->update(['revision' => 1]);
    $held = $target = $authorized = null;
    HandleOperation::run([
        'lock' => function ($context) use ($channel, $message, &$held, &$target): void {
            $held = app(ChannelAccess::class)->lock($context, ChannelId::from($channel->getKey()));
            $target = app(MessageTransitionsV2::class)->lock($context, $held, MessageId::from($message->getKey()));
            expect(fn () => app(MessageReadLocks::class)->fromOperation(clone $context, [$held]))->toThrow(LogicException::class);
        },
        'reauthorize' => function ($context) use (&$held, &$authorized): void {
            DB::beginTransaction();
            $authorized = app(ChannelAccess::class)->reauthorize($context, $held, ChannelAction::DeleteAnyMessage, ChannelAccessIntent::Write);
            DB::rollBack();
        },
        'persist' => function ($context) use (&$authorized, &$target): void {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $forged = (new ReflectionClass(AuthorizedChannel::class))->newInstanceWithoutConstructor();
            foreach ([$forged, $authorized] as $handle) {
                expect(fn () => app(MessageTransitionsV2::class)->transition($context, $handle, $target, new TransitionMessageStatus($target->snapshot->id, 1, MessageStatus::Hidden)))->toThrow(LogicException::class);
            }
            expect(DB::getQueryLog())->toBe([]);
        },
    ]);
    expect($message->fresh()->status)->toBe(MessageStatus::Sent);
});

it('denies a revoked seat and preserves null-action muted archived reads while refusing archived writes', function (): void {
    $channel = PortRows::channel();
    $seat = PortRows::seat($channel);
    $seat->update(['left_at' => now()]);
    $held = null;
    $phases = [
        'lock' => function ($context) use ($channel, &$held): void {
            $held = app(ChannelAccess::class)->lock($context, ChannelId::from($channel->getKey()));
        },
        'reauthorize' => function ($context) use (&$held): void {
            app(ChannelAccess::class)->reauthorize($context, $held, null);
        },
    ];
    expect(fn () => HandleOperation::run($phases))->toThrow(ActionNotAllowedException::class);
    $seat->update(['left_at' => null, 'muted_until' => now()->addDay()]);
    $channel->update(['archived_at' => now()]);
    HandleOperation::run($phases);
    $phases['reauthorize'] = function ($context) use (&$held): void {
        app(ChannelAccess::class)->reauthorize($context, $held, null, ChannelAccessIntent::Write);
    };
    expect(fn () => HandleOperation::run($phases))->toThrow(ChannelArchivedException::class);
});

it('rolls typed message transition and foreign owner writes back in one transaction', function (): void {
    $channel = PortRows::channel();
    PortRows::seat($channel, role: 'moderator');
    $message = PortRows::message($channel);
    $message->update(['revision' => 1]);
    $held = $target = $authorized = null;
    $proofObservations = [];
    expect(ConformanceProofControl::observeException(fn () => HandleOperation::run([
        'lock' => function ($context) use ($channel, $message, &$held, &$target): void {
            $held = app(ChannelAccess::class)->lock($context, ChannelId::from($channel->getKey()));
            $target = app(MessageTransitionsV2::class)->lock($context, $held, MessageId::from($message->getKey()));
        },
        'reauthorize' => function ($context) use (&$held, &$authorized): void {
            $authorized = app(ChannelAccess::class)->reauthorize($context, $held, ChannelAction::DeleteAnyMessage, ChannelAccessIntent::Write);
        },
        'persist' => function ($context) use (&$target, &$authorized): void {
            app(MessageTransitionsV2::class)->transition($context, $authorized, $target, new TransitionMessageStatus($target->snapshot->id, 1, MessageStatus::Hidden));
        },
        'project' => function (): void {
            throw new RuntimeException('owner row failed');
        },
    ]), $proofObservations, 'owner-write'))->toThrow(RuntimeException::class, 'owner row failed');
    expect($message->fresh()->status)->toBe(MessageStatus::Sent)->and($message->fresh()->revision)->toBe(1);
    ConformanceProofControl::verify('tests/Integration/Operations/LockedMessageHandleTest.php::rolls typed message transition and foreign owner writes back in one transaction', 'locked-message-rollback/v1', [
        'owner_write' => $proofObservations['owner-write'], 'transitioned_before_failure' => $target !== null && $authorized !== null,
        'status' => $message->fresh()->status->value, 'revision' => $message->fresh()->revision,
        'outcome' => $message->fresh()->status === MessageStatus::Sent && $message->fresh()->revision === 1 ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('proves physical sorted multi-channel contention without a reverse-order deadlock on server engines', function (string $strategy, bool $mapped, string $access): void {
    if (DB::getDriverName() === 'sqlite') {
        // SQLite has one writer; the per-key statement proof above covers its ordering.
        expect(DB::getDriverName())->toBe('sqlite');

        return;
    }
    $prefix = 'p22_'.$strategy.($mapped ? '_map' : '_prefix');
    $space = (new Space)->id('lock-proof')->connection(DB::getDefaultConnection())->tablePrefix($prefix)->idStrategy($strategy);

    if ($mapped) {
        $space->tables(['channels' => $prefix.'_custom_channels']);
    }
    $registry = spaceRegistryFixture(app(SpaceRegistry::class), $space);
    $space = $registry->get('lock-proof');
    $fixtures = new SchemaFixtures;
    $fixtures->migrate($space);
    $table = $space->table('channels');
    $ids = match ($strategy) {
        'bigint' => ['2', '10', '20'],
        'ulid' => [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()],
        default => [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()],
    };
    sort($ids, SORT_STRING);
    foreach ($ids as $id) {
        DB::table($table)->insert(['id' => $id, 'type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => 'reader', 'created_at' => now(), 'updated_at' => now()]);
    }
    $paths = $processes = [];
    $payloadDirectory = null;

    try {
        // Concurrent engines and workers must own separate payload directories.
        $directory = sys_get_temp_dir().'/chatom-channel-locks-'.DB::getDriverName().'-'.getmypid().'-'.bin2hex(random_bytes(8));

        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Unable to create the channel-lock proof payload directory.');
        }
        $payloadDirectory = $directory;
        DB::beginTransaction();
        DB::table($table)->where('id', $ids[2])->lockForUpdate()->first();
        foreach (['A' => array_reverse($ids), 'B' => [$ids[1], $ids[2], $ids[0]]] as $name => $input) {
            $path = $payloadDirectory.'/lock-'.bin2hex(random_bytes(6)).'.json';
            $paths[] = $path;
            file_put_contents($path, json_encode(['connection' => DB::connection()->getConfig(), 'prefix' => $prefix, 'table' => $table, 'mapped' => $mapped, 'strategy' => $strategy, 'ids' => $input, 'access' => $access], JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, getcwd().'/tests/Support/Composition/bin/operation-lock-actor.php', $path], getcwd(), timeout: 20);
            $process->start();
            $processes[$name] = $process;
            $deadline = microtime(true) + 8;
            do {
                $out = $process->getOutput();

                if (($name === 'A' && substr_count($out, 'locked') >= 2) || ($name === 'B' && str_contains($out, 'started'))) {
                    break;
                }
                usleep(20_000);
            } while (microtime(true) < $deadline && $process->isRunning());
            expect($out)->toContain($name === 'A' ? 'locked' : 'started');

            if ($name === 'A') {
                expect(substr_count($out, 'locked'))->toBe(2);
                config(['database.connections.p22_probe' => DB::connection()->getConfig()]);
                $probe = DB::connection('p22_probe');
                foreach (array_slice($ids, 0, 2) as $held) {
                    $blocked = false;
                    $probe->beginTransaction();

                    try {
                        $probe->table($table)->where('id', $held)->lock('for update nowait')->first();
                    } catch (QueryException $error) {
                        $blocked = (string) $error->getCode() === '55P03' || (int) ($error->errorInfo[1] ?? 0) === 3572;
                    } finally {
                        $probe->rollBack();
                    }
                    expect($blocked)->toBeTrue();
                }
            }
        }
        DB::commit();
        $backends = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
            $events = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_filter(explode("\n", trim($process->getOutput()))));
            $backends[] = $events[0]['started'];
            $locked = array_values(array_map(fn ($event) => (string) $event['locked'][0], array_filter($events, fn ($event) => isset($event['locked']))));
            expect($locked)->toBe($ids)->and(end($events)['done'])->toBeTrue();
        }
        expect($backends[0])->not->toBe($backends[1]);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        foreach ($paths as $path) {
            @unlink($path);
        }

        if ($payloadDirectory !== null) {
            rmdir($payloadDirectory);
        }
        DB::purge('p22_probe');
        $fixtures->rollback($space);
    }
})->with(['uuid7', 'ulid', 'bigint'])->with(['prefixed' => false, 'mapped' => true])->with(['index', 'scan']);
