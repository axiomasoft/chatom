<?php

declare(strict_types=1);
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Broadcasting\Internal\Services\BroadcastDomainEvents;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Webhooks\Internal\Services\WebhookFanout;

it('keeps the engine free of companion requires', function (): void {
    $engine = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($engine['require']))->each->not->toStartWith('axiomasoft/chatom-')
        ->and($engine['require'])->not->toHaveKey('axiomasoft/chatom-forum')
        ->and($engine['suggest'])->toHaveKeys([
            'axiomasoft/chatom-search',
        ]);
});

it('pins the batteries metapackage to engine, attachments, webhooks, broadcasting, and presence', function (): void {
    $meta = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/full/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($meta['type'])->toBe('metapackage')
        ->and($meta['require'])->toBe([
            'axiomasoft/chatom' => 'self.version',
            'axiomasoft/chatom-attachments' => 'self.version',
            'axiomasoft/chatom-presence' => 'self.version',
            'php' => '^8.4',
            'axiomasoft/chatom-webhooks' => 'self.version',
            'axiomasoft/chatom-broadcasting' => 'self.version',
        ]);
});

it('ships extracted classes from the package src roots with their declared module names', function (): void {
    $root = dirname(__DIR__, 2);
    $classes = [
        'broadcasting' => [BroadcastDomainEvents::class, 'Internal/Services/BroadcastDomainEvents.php', 'BroadcastingServiceProvider.php'],
        'webhooks' => [WebhookFanout::class, 'Internal/Services/WebhookFanout.php', 'WebhooksServiceProvider.php'],
        'attachments' => [EloquentAttachmentStoreRepository::class, 'Internal/Persistence/EloquentAttachmentStoreRepository.php', 'AttachmentsServiceProvider.php'],
        'presence' => [CachePresenceStore::class, 'Internal/Drivers/CachePresenceStore.php', 'PresenceServiceProvider.php'],
        'search' => [SearchService::class, 'Internal/Services/SearchService.php', 'SearchServiceProvider.php'],
    ];

    foreach ($classes as $package => [$class, $path, $providerPath]) {
        $directory = "{$root}/packages/{$package}";
        $manifest = json_decode((string) file_get_contents("{$directory}/composer.json"), true, flags: JSON_THROW_ON_ERROR);

        $prefix = 'Chatom\\'.ucfirst($package).'\\';

        expect($manifest['autoload']['psr-4'])->toBe([$prefix => 'src/'])
            ->and("{$directory}/src/{$path}")->toBeFile()
            ->and("{$directory}/src/{$providerPath}")->toBeFile()
            ->and("{$directory}/moved")->not->toBeDirectory()
            ->and(class_exists($class))->toBeTrue();
    }
});
