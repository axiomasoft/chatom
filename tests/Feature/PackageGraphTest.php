<?php

declare(strict_types=1);
use Chatom\Broadcasting\BroadcastDomainEvents;
use Chatom\Presence\CachePresenceStore;
use Chatom\Repositories\Attachments\EloquentAttachmentStoreRepository;
use Chatom\Services\Messages\SearchService;

it('keeps the engine free of companion requires', function (): void {
    $engine = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($engine['require']))->each->not->toStartWith('axioma-studio/chatom-')
        ->and($engine['require'])->not->toHaveKey('chatom/forum')
        ->and($engine['suggest'])->toHaveKeys([
            'axioma-studio/chatom-search',
            'axioma-studio/chatom-push',
        ]);
});

it('pins the batteries metapackage to engine, delivery, attachments, and presence', function (): void {
    $meta = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/full/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($meta['type'])->toBe('metapackage')
        ->and($meta['require'])->toBe([
            'axioma-studio/chatom' => 'self.version',
            'axioma-studio/chatom-delivery' => 'self.version',
            'axioma-studio/chatom-attachments' => 'self.version',
            'axioma-studio/chatom-presence' => 'self.version',
            'php' => '^8.4',
        ]);
});

it('ships extracted classes from the package src roots with their public names', function (): void {
    $root = dirname(__DIR__, 2);
    $classes = [
        'delivery' => [BroadcastDomainEvents::class, 'Broadcasting/BroadcastDomainEvents.php', 'Delivery/DeliveryServiceProvider.php'],
        'attachments' => [EloquentAttachmentStoreRepository::class, 'Repositories/Attachments/EloquentAttachmentStoreRepository.php', 'Attachments/AttachmentsServiceProvider.php'],
        'presence' => [CachePresenceStore::class, 'Presence/CachePresenceStore.php', 'Presence/Package/PresenceServiceProvider.php'],
        'search' => [SearchService::class, 'Services/Messages/SearchService.php', 'Search/SearchServiceProvider.php'],
    ];

    foreach ($classes as $package => [$class, $path, $providerPath]) {
        $directory = "{$root}/packages/{$package}";
        $manifest = json_decode((string) file_get_contents("{$directory}/composer.json"), true, flags: JSON_THROW_ON_ERROR);

        expect($manifest['autoload']['psr-4'])->toBe(['Chatom\\' => 'src/'])
            ->and("{$directory}/src/{$path}")->toBeFile()
            ->and("{$directory}/src/{$providerPath}")->toBeFile()
            ->and("{$directory}/moved")->not->toBeDirectory()
            ->and(class_exists($class))->toBeTrue();
    }
});
