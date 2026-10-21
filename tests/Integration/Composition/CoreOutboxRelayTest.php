<?php

declare(strict_types=1);

use Chatom\Outbox\Internal\Models\OutboxMessage;
use Chatom\Tests\Fixtures\Outbox\AcmeOutboxConsumer;
use Chatom\Tests\Fixtures\Outbox\WithAcmeOutbox;
use Chatom\Tests\Fixtures\Packages\WithoutPackages;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class, WithoutPackages::class, WithAcmeOutbox::class);

/**
 * O2.6 / F22: `chatom:relay` belongs to core. With no module active (webhooks included) it still completes the
 * open intents of a third-party OutboxConsumer; the webhooks-only commands are absent.
 */
beforeEach(function (): void {
    AcmeOutboxConsumer::$consumed = [];
});

function coreRelayIntent(string $eventId, string $status = 'open'): OutboxMessage
{
    return OutboxMessage::query()->create([
        'event_id' => $eventId,
        'space' => 'default',
        'topic' => (string) Str::uuid7(),
        'event' => 'message.created',
        'payload' => ['message_id' => 'm-1'],
        'available_at' => now()->subSecond(),
        'status' => $status,
        'attempts' => 0,
    ]);
}

it('registers chatom:relay in core and leaves the webhook commands to the module', function (): void {
    $commands = array_keys(app(Kernel::class)->all());

    expect($commands)->toContain('chatom:relay')
        ->not->toContain('chatom:webhooks:retry')
        ->not->toContain('chatom:webhooks:redrive')
        ->not->toContain('chatom:redrive');
});

it('completes open intents of a third-party consumer without the webhooks module', function (): void {
    $open = coreRelayIntent('evt-open');
    $pending = coreRelayIntent('evt-pending', 'pending');
    $done = coreRelayIntent('evt-done', 'settled');

    $this->artisan('chatom:relay')->assertSuccessful();

    expect(AcmeOutboxConsumer::$consumed)->toEqualCanonicalizing(['default:evt-open', 'default:evt-pending'])
        ->and($open->refresh()->status)->toBe('fanned')
        ->and($pending->refresh()->status)->toBe('fanned')
        ->and($done->refresh()->status)->toBe('settled');
});

it('is idempotent and honours --limit', function (): void {
    coreRelayIntent('evt-a');
    coreRelayIntent('evt-b');

    $this->artisan('chatom:relay', ['--limit' => 1])->assertSuccessful();
    expect(AcmeOutboxConsumer::$consumed)->toHaveCount(1);

    $this->artisan('chatom:relay')->assertSuccessful();
    $this->artisan('chatom:relay')->assertSuccessful();
    expect(AcmeOutboxConsumer::$consumed)->toHaveCount(2)
        ->and(OutboxMessage::query()->where('status', 'fanned')->count())->toBe(2);
});
