<?php

declare(strict_types=1);
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Webhooks\Internal\Services\WebhookFanout;

it('keeps the engine free of companion requires', function (): void {
    $engine = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($engine['require']))->each->not->toStartWith('axiomasoft/chatom-')
        ->and($engine['require'])->not->toHaveKey('axiomasoft/chatom-forum')
        ->and($engine['suggest'])->toHaveKey('illuminate/redis')
        ->and($engine['suggest'])->not->toHaveKey('axiomasoft/chatom-search');
});

it('pins the batteries metapackage to engine, attachments and webhooks', function (): void {
    $meta = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/full/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($meta['type'])->toBe('metapackage')
        ->and($meta['require'])->toBe([
            'axiomasoft/chatom' => 'self.version',
            'axiomasoft/chatom-attachments' => 'self.version',
            'php' => '^8.4',
            'axiomasoft/chatom-webhooks' => 'self.version',
        ]);
});

it('ships extracted classes from the package src roots with their declared module names', function (): void {
    $root = dirname(__DIR__, 2);
    $classes = [
        'webhooks' => [WebhookFanout::class, 'Internal/Services/WebhookFanout.php', 'WebhooksServiceProvider.php'],
        'attachments' => [EloquentAttachmentStoreRepository::class, 'Internal/Persistence/EloquentAttachmentStoreRepository.php', 'AttachmentsServiceProvider.php'],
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

it('ships the broadcasting, presence and search adapters inside the engine package with no provider of their own', function (): void {
    $core = dirname(__DIR__, 2).'/packages/core';
    $adapters = [
        'Broadcasting' => [PublishMutation::class, 'Internal/Pipeline/PublishMutation.php'],
        'Presence' => [CachePresenceStore::class, 'Internal/Drivers/CachePresenceStore.php'],
        'Search' => [SearchService::class, 'Internal/Services/SearchService.php'],
    ];

    foreach ($adapters as $zone => [$class, $path]) {
        expect("{$core}/src/{$zone}/{$path}")->toBeFile()
            ->and("{$core}/src/{$zone}/{$zone}ServiceProvider.php")->not->toBeFile()
            ->and("{$core}/src/{$zone}/Internal/{$zone}Plugin.php")->toBeFile()
            ->and(dirname(__DIR__, 2).'/packages/'.strtolower($zone))->not->toBeDirectory()
            ->and(class_exists($class))->toBeTrue();
    }
});
