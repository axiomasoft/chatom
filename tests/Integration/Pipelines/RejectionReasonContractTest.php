<?php

declare(strict_types=1);

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Channels\Models\Channel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Members\Enums\MemberRole;
use Chatom\Members\Models\ChannelMember;
use Chatom\Messages\Contracts\RejectionReason;
use Chatom\Messages\Enums\RejectionCode;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Data\ContentRejection;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Internal\Services\RejectionReasons;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\PipelineViolationException;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Operations\Pipeline\Stage;
use Chatom\Operations\Pipeline\StageDefinition;
use Chatom\Testkit\Internal\Concerns\ProvidesTestActorType;
use Chatom\Testkit\PipelineTesting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/**
 * Typed rejection reasons: the core cases are the machine strings published before plugin reasons existed, byte for
 * byte; a plugin reason carries its plugin id as prefix; a reason no enabled plugin owns, or one reusing a core
 * string, never reaches the caller.
 */
uses(RefreshDatabase::class);

const REJECTION_ACTOR = '5d0c8a3e-61f2-7b94-8e05-2a7c9d1b3f46';

beforeEach(function (): void {
    ChatomConfig::set('chatom.drivers.broadcast', 'null');
    RejectingStage::$reason = null;

    $resolver = new class implements ActorProvider
    {
        use ProvidesTestActorType;

        public function fromRequest(Request $request): ?Actor
        {
            return $request->header('X-Chatom-Actor') === REJECTION_ACTOR ? rejectionActor() : null;
        }

        public function resolveById(string|int $id): ?Actor
        {
            return (string) $id === REJECTION_ACTOR ? rejectionActor() : null;
        }
    };

    ChatomConfig::set('chatom.actors.providers', [$resolver::class]);
    app()->instance($resolver::class, $resolver);
});

function rejectionActor(): Actor
{
    return new class implements Actor
    {
        public function getChatomId(): string
        {
            return REJECTION_ACTOR;
        }

        public function getChatomName(): string
        {
            return 'Rejected';
        }

        public function getChatomAvatar(): ?string
        {
            return null;
        }
    };
}

function rejectionChannel(): Channel
{
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => REJECTION_ACTOR]);
    ChannelMember::query()->create([
        'channel_id' => $channel->getKey(), 'actor_type' => 'user', 'actor_id' => REJECTION_ACTOR,
        'channel_role' => MemberRole::Member, 'joined_at' => now(), 'notifications' => true,
    ]);

    return $channel;
}

/** Contribute a Validate stage of message.send that rejects with the reason a test sets; returns its plugin id. */
function rejectingPlugin(): string
{
    $before = app(RuntimeDefinitions::class)->plugins->order;
    PipelineTesting::stage(app(), StageDefinition::make('test.reject')->for('message.send')->in(Phase::Validate)->handledBy(RejectingStage::class));
    ChatomConfig::override([]);
    $added = array_values(array_diff(app(RuntimeDefinitions::class)->plugins->order, $before));

    expect($added)->toHaveCount(1);

    return $added[0];
}

/** @return array<string, mixed> */
function rejectionBaseline(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/Contracts/rejection-reasons.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('keeps every core reason of the baseline byte for byte', function (): void {
    $baseline = rejectionBaseline();
    $cases = array_column($baseline['core'], 'value', 'case');

    expect(array_column(array_map(static fn (RejectionCode $code): array => ['case' => $code->name, 'value' => $code->value], RejectionCode::cases()), 'value', 'case'))->toBe($cases);

    foreach (RejectionCode::cases() as $code) {
        expect($code->code())->toBe($code->value);
    }
});

it('throws every baseline reason from the place that threw its string', function (): void {
    $root = dirname(__DIR__, 3);

    foreach (rejectionBaseline()['core'] as $reason) {
        foreach ($reason['sites'] as $site) {
            expect((string) file_get_contents("{$root}/{$site}"))->toContain("RejectionCode::{$reason['case']}");
        }
    }
});

it('spells a refined content rejection as before', function (): void {
    expect((new ContentRejection('max_depth_exceeded'))->code())->toBe('content_invalid:max_depth_exceeded')
        ->and((new MessageRejectedException(new ContentRejection('too_many_nodes')))->getMessage())->toBe('content_invalid:too_many_nodes');
});

it('accepts core reasons and plugin reasons under an enabled plugin id only', function (string $code, ?string $problem): void {
    $reasons = new RejectionReasons(['acme', 'acme.badge']);
    $found = $reasons->problem(new RejectionTestReason($code));

    expect($problem === null ? $found === null : str_contains((string) $found, 'REJECTION_REASON_UNREGISTERED') && str_contains((string) $found, $problem))->toBeTrue((string) $found);
})->with([
    'plugin reason' => ['acme.badge.empty', null],
    'longest owner wins' => ['acme.badge.too_long', null],
    'outer owner' => ['acme.quota', null],
    'no prefix' => ['badge_empty', 'has no "<plugin id>." prefix of an enabled plugin'],
    'disabled plugin' => ['other.empty', 'has no "<plugin id>." prefix of an enabled plugin'],
    'bare plugin id' => ['acme.badge.', 'has no "<plugin id>." prefix of an enabled plugin'],
    'core collision' => ['muted', 'collides with a core reason'],
    'content collision' => ['content_invalid:forged', 'collides with a core reason'],
]);

it('always accepts the core reasons', function (): void {
    $reasons = new RejectionReasons([]);

    foreach (RejectionCode::cases() as $code) {
        expect($reasons->problem($code))->toBeNull();
    }

    expect($reasons->problem(new ContentRejection('node_invalid_child')))->toBeNull();
});

it('rejects a send with the code of a plugin reason', function (): void {
    $plugin = rejectingPlugin();
    RejectingStage::$reason = new RejectionTestReason("{$plugin}.blocked");
    $channel = rejectionChannel();

    try {
        app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: rejectionActor(), body: 'hello'));
        test()->fail('The plugin stage did not reject the send.');
    } catch (MessageRejectedException $exception) {
        expect($exception->reason()->code())->toBe("{$plugin}.blocked");
    }

    expect(Message::query()->count())->toBe(0);
});

it('turns a reason no enabled plugin owns into a pipeline violation', function (string $code): void {
    rejectingPlugin();
    RejectingStage::$reason = new RejectionTestReason($code);
    $channel = rejectionChannel();

    expect(fn () => app(MessageService::class)->send(new SendMessageInput(channelId: (string) $channel->getKey(), sender: rejectionActor(), body: 'hello')))
        ->toThrow(PipelineViolationException::class, 'REJECTION_REASON_UNREGISTERED')
        ->and(Message::query()->count())->toBe(0);
})->with(['badge_empty', 'muted', 'nobody.blocked']);

it('publishes the reason code as the machine reason of message_rejected', function (): void {
    $plugin = rejectingPlugin();
    $channel = rejectionChannel();
    $send = fn () => $this->postJson(route('chatom.messages.store', ['channel' => $channel->getKey()]), ['body' => 'hello'], ['X-Chatom-Actor' => REJECTION_ACTOR]);

    RejectingStage::$reason = RejectionCode::Muted;
    $send()->assertStatus(422)->assertJson(['code' => 'message_rejected', 'reason' => 'muted']);

    RejectingStage::$reason = new RejectionTestReason("{$plugin}.blocked");
    $send()->assertStatus(422)->assertJson(['code' => 'message_rejected', 'reason' => "{$plugin}.blocked"]);
});

it('never publishes a reason no enabled plugin owns', function (): void {
    Route::post('chatom-test/reject', static fn () => throw new MessageRejectedException(new RejectionTestReason('nobody.blocked')))->name('chatom.test.reject');

    $response = $this->postJson('chatom-test/reject');

    expect($response->status())->toBe(500)
        ->and($response->json('code'))->toBe('internal_error')
        ->and($response->json())->not->toHaveKey('reason');
});

/** A plugin reason with a code chosen per test; plugins normally declare a string-backed enum. */
final readonly class RejectionTestReason implements RejectionReason
{
    public function __construct(private string $code) {}

    public function code(): string
    {
        return $this->code;
    }
}

final class RejectingStage implements Stage
{
    public static ?RejectionReason $reason = null;

    public function handle(OperationContext $context): void
    {
        if (self::$reason instanceof RejectionReason) {
            throw new MessageRejectedException(self::$reason);
        }
    }
}
