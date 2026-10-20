<?php

declare(strict_types=1);
use Chatom\Attachments\Internal\Persistence\EloquentAttachmentStoreRepository;
use Chatom\Broadcasting\Internal\Pipeline\PublishMutation;
use Chatom\Presence\Internal\Drivers\CachePresenceStore;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Webhooks\Internal\Services\WebhookFanout;

it('keeps the engine free of companion requires', function (): void {
    $engine = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/packages/core/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($engine['require']))->each->not->toStartWith('axiomasoft/chatom-')
        ->and($engine['require'])->not->toHaveKey('axiomasoft/chatom-forum')
        ->and($engine['suggest'])->toHaveKey('illuminate/redis')
        ->and($engine['suggest'])->not->toHaveKey('axiomasoft/chatom-search');
});

it('ships exactly the Composer packages declared by the catalogue and no metapackage', function (): void {
    $root = dirname(__DIR__, 2);
    $catalogue = OwnersCatalogue::repository();
    $manifests = array_values($catalogue->composerManifests());
    expect($manifests)->toEqualCanonicalizing(glob($root.'/packages/*/composer.json') ?: []);

    foreach ($manifests as $manifest) {
        $json = json_decode((string) file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
        expect($json['type'])->toBe('library');
    }
});

it('ships companion classes from their declared source roots and Composer namespaces', function (): void {
    $root = dirname(__DIR__, 2);
    $classes = [
        'webhooks' => [WebhookFanout::class, 'Internal/Services/WebhookFanout.php', 'WebhooksServiceProvider.php'],
        'attachments' => [EloquentAttachmentStoreRepository::class, 'Internal/Persistence/EloquentAttachmentStoreRepository.php', 'AttachmentsServiceProvider.php'],
    ];

    $catalogue = OwnersCatalogue::repository();

    foreach ($classes as $package => [$class, $path, $providerPath]) {
        $source = $catalogue->sourceRoots()[$package];
        $composer = $catalogue->composerManifestOf($package);
        $manifest = json_decode((string) file_get_contents($composer), true, flags: JSON_THROW_ON_ERROR);
        $prefix = 'Chatom\\'.ucfirst($package).'\\';

        expect(realpath(dirname($composer).'/'.$manifest['autoload']['psr-4'][$prefix]))->toBe($source)
            ->and("{$source}/{$path}")->toBeFile()
            ->and("{$source}/{$providerPath}")->toBeFile()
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
