<?php

declare(strict_types=1);

use Chatom\Messages\Internal\Drivers\NullSearchDriver;
use Chatom\Notifications\Data\PushNotificationData;
use Chatom\Notifications\Internal\Drivers\NullPushDriver;
use Chatom\Realtime\Internal\Drivers\NullBroadcastDriver;
use Chatom\Storage\Exceptions\StorageDriverUnavailableException;
use Chatom\Storage\Internal\Drivers\NullStorageDriver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;

it('swallows every broadcast fan-out without throwing', function (): void {
    $driver = new NullBroadcastDriver;

    $driver->toChannel('ch-1', 'message.created', ['id' => 'm-1']);
    $driver->toUser('a6048cbd-ca02-ecd4-9376-1171122c6735', 'message.created', ['id' => 'm-1']);
    $driver->toUser(7, 'message.created', ['id' => 'm-1']);
    $driver->toPresence('ch-1', 'user.typing', ['user' => 'a6048cbd-ca02-ecd4-9376-1171122c6735']);

    expect(true)->toBeTrue();
});

it('drops every push notification without throwing', function (): void {
    $driver = new NullPushDriver;
    $notification = new PushNotificationData(title: 'Hi', body: 'New message');

    $driver->send('a6048cbd-ca02-ecd4-9376-1171122c6735', $notification);
    $driver->send(42, $notification);
    $driver->sendBulk(['a6048cbd-ca02-ecd4-9376-1171122c6735', 'u-2'], $notification);
    $driver->sendBulk([], $notification);

    expect(true)->toBeTrue();
});

it('throws StorageDriverUnavailableException when asked to store bytes', function (): void {
    (new NullStorageDriver)->store(UploadedFile::fake()->create('doc.pdf', 10), 'attachments');
})->throws(StorageDriverUnavailableException::class);

it('reports deletion as a no-op false', function (): void {
    expect((new NullStorageDriver)->delete('https://cdn/x.png'))->toBeFalse();
});

it('returns the locator unchanged from temporaryUrl', function (): void {
    $driver = new NullStorageDriver;

    expect($driver->temporaryUrl('https://cdn/x.png'))->toBe('https://cdn/x.png')
        ->and($driver->temporaryUrl('https://cdn/x.png', 60))->toBe('https://cdn/x.png');
});

it('drops search indexing without throwing', function (): void {
    $driver = new NullSearchDriver;

    $driver->indexMessage('ch-1', 'm-1', 'hello world');
    $driver->indexMessage('ch-1', 'm-2', 'hello world', ['lang' => 'en']);
    $driver->deleteMessage('m-1');

    expect(true)->toBeTrue();
});

it('returns an empty collection from search', function (): void {
    $result = (new NullSearchDriver)->search('ch-1', 'anything');

    expect($result)->toBeInstanceOf(Collection::class)
        ->and($result)->toBeEmpty();
});
