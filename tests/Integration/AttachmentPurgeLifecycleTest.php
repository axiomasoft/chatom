<?php

declare(strict_types=1);

use Chatom\Attachments\Enums\AttachmentType;
use Chatom\Attachments\Enums\MediaState;
use Chatom\Attachments\Models\Attachment;
use Chatom\Channels\Models\Channel;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Internal\Services\MessageService;
use Chatom\Messages\Models\Message;
use Chatom\Storage\Contracts\StorageDriver;
use Chatom\Testkit\DriverTesting;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\UploadedFile;

uses(DatabaseMigrations::class);

function purgeMessageWithAttachment(string $driver): Message
{
    $actor = '717982dd-6ff5-72fd-8e4c-2d9ceb205148';
    $channel = Channel::query()->create(['type' => 'messaging', 'created_by_type' => 'user', 'created_by_id' => $actor]);
    $message = Message::query()->create([
        'channel_id' => $channel->getKey(),
        'sender_type' => 'user', 'sender_id' => $actor,
        'type' => 'regular',
        'status' => 'sent',
        'body' => 'purge me',
    ]);
    Attachment::query()->create([
        'message_id' => $message->getKey(),
        'type' => AttachmentType::Document,
        'url' => 'memory://blob',
        'storage_key' => 'memory://blob',
        'storage_driver' => $driver,
        'size_bytes' => 4,
        'state' => MediaState::Finalized,
    ]);

    return $message;
}

it('retains the message and attachment reference until blob deletion succeeds', function (): void {
    $driver = new class implements StorageDriver
    {
        public int $deletes = 0;

        public function store(UploadedFile $file, string $path): string
        {
            return 'memory://blob';
        }

        public function delete(string $url): bool
        {
            return ++$this->deletes > 1;
        }

        public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
        {
            return $url;
        }
    };
    DriverTesting::register(app(), 'storage', 'purge-retry', fn () => $driver);
    $message = purgeMessageWithAttachment('purge-retry');

    expect(fn () => app(MessageService::class)->purge($message))
        ->toThrow(MessageRejectedException::class);
    expect(Message::query()->whereKey($message->getKey())->exists())->toBeTrue()
        ->and(Attachment::query()->where('message_id', $message->getKey())->exists())->toBeTrue();

    app(MessageService::class)->purge($message->fresh());
    expect(Message::query()->whereKey($message->getKey())->exists())->toBeFalse()
        ->and(Attachment::query()->where('message_id', $message->getKey())->exists())->toBeFalse()
        ->and($driver->deletes)->toBe(2);
});

it('waits for pending delivery but lets suppressed delivery release the blob', function (): void {
    $driver = new class implements StorageDriver
    {
        public int $deletes = 0;

        public function store(UploadedFile $file, string $path): string
        {
            return 'memory://blob';
        }

        public function delete(string $url): bool
        {
            $this->deletes++;

            return true;
        }

        public function temporaryUrl(string $url, int $ttlSeconds = 3600): string
        {
            return $url;
        }
    };
    DriverTesting::register(app(), 'storage', 'purge-delivery', fn () => $driver);
    $message = purgeMessageWithAttachment('purge-delivery');
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default',
        'url' => 'https://hooks.example.test/in',
        'events' => ['message.created'],
        'signing_secret' => 'whsec_K7gNU3sdo+OL0wNhqoVWhr3g6s1xYv72ol/pe/Unols=',
    ]);
    $delivery = WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'payload' => ['message_id' => (string) $message->getKey()],
        'status' => 'pending',
    ]);

    expect(fn () => app(MessageService::class)->purge($message))
        ->toThrow(MessageRejectedException::class);
    expect($driver->deletes)->toBe(0)
        ->and(Message::query()->whereKey($message->getKey())->exists())->toBeTrue();

    $delivery->update(['status' => 'suppressed']);
    app(MessageService::class)->purge($message->fresh());
    expect(Message::query()->whereKey($message->getKey())->exists())->toBeFalse()
        ->and($driver->deletes)->toBe(1);
});
