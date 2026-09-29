<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Channels\Models\Channel;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\Services\ExtensionActionService;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Poll\Internal\Models\PollVote;
use Chatom\Poll\Internal\Schema\PollIntegritySchema;
use Chatom\Poll\Models\Internal\PollExtension;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

afterEach(function (): void {
    if (getenv('DB_CONNECTION') === 'pgsql') {
        Schema::connection('testing')->dropAllTables();
        Artisan::call('migrate', ['--database' => 'testing', '--force' => true]);
    }
});

it('serializes poll votes and close on a populated PostgreSQL instance', function (): void {
    if (getenv('DB_CONNECTION') !== 'pgsql') {
        test()->markTestSkipped('Requires an isolated PostgreSQL test database.');
    }

    Schema::connection('testing')->dropAllTables();
    expect(Artisan::call('migrate', ['--database' => 'testing', '--force' => true]))->toBe(0);

    $actor = new class implements Actor
    {
        public function getChatomId(): string
        {
            return '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
        }

        public function getChatomName(): string
        {
            return 'Poll voter';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };

    $channel = Channel::query()->create([
        'type' => 'messaging',
        'created_by' => $actor->getChatomId(),
    ]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(),
        'user_id' => $actor->getChatomId(),
        'channel_role' => MemberRole::Member,
        'joined_at' => now(),
        'notifications' => true,
    ]);

    $message = app(MessageService::class)->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: '',
        content: MessageDocument::fromArray([
            'type' => 'doc',
            'content' => [[
                'type' => 'extension',
                'attrs' => [
                    'ext' => 'chatom.poll',
                    'instanceId' => 'poll-race',
                    'version' => 1,
                    'fallbackText' => '[poll] Pick one',
                    'data' => [
                        'question' => 'Pick one',
                        'options' => [
                            ['id' => 'A', 'label' => 'Alpha'],
                            ['id' => 'B', 'label' => 'Beta'],
                        ],
                        'allowMultiselect' => false,
                    ],
                ],
            ]],
        ]),
    ));
    $poll = PollExtension::query()->where('message_id', $message->getKey())->firstOrFail();

    config()->set('database.connections.poll_competitor', config('database.connections.testing'));
    $competitor = DB::connection('poll_competitor');
    $competitor->beginTransaction();
    $competitor->table(PollExtension::TABLE)->where('id', $poll->getKey())->lockForUpdate()->first();
    DB::connection('testing')->statement("SET lock_timeout TO '300ms'");

    try {
        $blocked = null;

        try {
            app(ExtensionActionService::class)->act($message, 'poll-race', 'vote', 'A', $actor);
        } catch (QueryException $exception) {
            $blocked = $exception;
        }

        expect($blocked)->toBeInstanceOf(QueryException::class)
            ->and((string) $blocked?->getCode())->toBe('55P03')
            ->and(PollVote::query()->count())->toBe(0);
    } finally {
        $competitor->rollBack();
        DB::connection('testing')->statement('SET lock_timeout TO DEFAULT');
    }

    $service = app(ExtensionActionService::class);
    $service->act($message, 'poll-race', 'vote', 'A', $actor);
    expect(PollVote::query()->count())->toBe(1);

    $competitor->beginTransaction();
    $competitor->table(PollExtension::TABLE)->where('id', $poll->getKey())->lockForUpdate()->first();
    DB::connection('testing')->statement("SET lock_timeout TO '300ms'");

    try {
        $blockedClose = null;

        try {
            $service->act($message, 'poll-race', 'close', null, $actor);
        } catch (QueryException $exception) {
            $blockedClose = $exception;
        }

        expect($blockedClose)->toBeInstanceOf(QueryException::class)
            ->and((string) $blockedClose?->getCode())->toBe('55P03');
    } finally {
        $competitor->rollBack();
        DB::connection('testing')->statement('SET lock_timeout TO DEFAULT');
    }

    expect(PollExtension::query()->findOrFail($poll->getKey())->data['closed'] ?? false)->toBeFalse();

    $service->act($message, 'poll-race', 'close', null, $actor);
    expect(fn () => $service->act($message, 'poll-race', 'vote', 'A', $actor))
        ->toThrow(ValidationException::class);

    $data = PollExtension::query()->findOrFail($poll->getKey())->data;
    expect($data['closed'])->toBeTrue()
        ->and($data['totalVotes'])->toBe(1)
        ->and(PollVote::query()->count())->toBe(1);

    $integrity = new PollIntegritySchema;
    $integrity->revert();
    $integrity->apply();
    expect(PollVote::query()->where('poll_instance_id', $poll->getKey())->count())->toBe(1);

    $invalidOption = null;

    try {
        PollVote::query()->create([
            'poll_instance_id' => $poll->getKey(),
            'user_id' => $actor->getChatomId(),
            'option_id' => '',
        ]);
    } catch (QueryException $exception) {
        $invalidOption = $exception;
    }

    expect($invalidOption)->toBeInstanceOf(QueryException::class)
        ->and((string) $invalidOption?->getCode())->toBe('23514');
});
