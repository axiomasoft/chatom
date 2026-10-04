<?php

declare(strict_types=1);

use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Internal\Data\EditMessageInput;
use Chatom\Messages\Internal\Data\SendMessageInput;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Testkit\PackageTestCase;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;

require_once PackageTestCase::supportFile('RecoveryFixtures.php');

uses(RefreshDatabase::class);

it('stages committed message revisions and positions for create, edit and delete webhooks', function (): void {
    Bus::fake();
    WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.test/events',
        'events' => ['message.created', 'message.updated', 'message.deleted'],
        'signing_secret' => 'whsec_nK8Gu0Q2zb+iCvkSGmJrwQk8T1SzHA+pN5V4VhNTRbY=',
        'is_active' => true,
    ]);
    $actor = recoveryActor('11111111-1111-7111-8111-111111111111');
    $channel = recoveryChannel([(string) $actor->getChatomId()]);
    $service = app(MessageService::class);
    $message = $service->send(new SendMessageInput(
        channelId: (string) $channel->getKey(),
        sender: $actor,
        body: 'first',
    ));
    $edited = $service->edit(
        message: $message,
        data: new EditMessageInput(body: 'second', expectedRevision: 1),
        actor: $actor,
    );
    $service->delete($edited, $actor, DeleteScope::Everyone, 2);

    $payloads = WebhookDelivery::query()->orderBy('event')->get()->pluck('payload', 'event');
    expect($payloads['message.created']['__resource_revision'])->toBe(1)
        ->and($payloads['message.updated']['__resource_revision'])->toBe(2)
        ->and($payloads['message.deleted']['__resource_revision'])->toBe(3)
        ->and($payloads['message.created']['__channel_position'])->toBe(1)
        ->and($payloads['message.updated']['__channel_position'])->toBe(1)
        ->and($payloads['message.deleted']['__channel_position'])->toBe(1);
});
