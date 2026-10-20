<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Illuminate\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->catalogueRoot = sys_get_temp_dir().'/chatom-catalogue-'.bin2hex(random_bytes(8));
});

afterEach(function (): void {
    (new Filesystem)->deleteDirectory($this->catalogueRoot);
});

function catalogueManifest(string $root, string $slug, array $chatom): void
{
    (new Filesystem)->ensureDirectoryExists($root.'/packages/'.$slug.'/src');
    file_put_contents($root.'/packages/'.$slug.'/composer.json', json_encode([
        'autoload' => ['psr-4' => ['Fixture\\'.ucfirst($slug).'\\' => 'src/']],
        'extra' => ['chatom' => $chatom],
    ], JSON_THROW_ON_ERROR));
}

test('catalogue reads per-package owns and transitional core module owners', function (): void {
    catalogueManifest($this->catalogueRoot, 'core', [
        'owns' => ['namespaces' => ['Chatom\\'], 'paths' => ['packages/core/src']],
        'owners' => ['voice-message' => ['namespaces' => ['Chatom\\VoiceMessage\\'], 'paths' => ['packages/core/modules/voice-message/src']]],
    ]);
    (new Filesystem)->ensureDirectoryExists($this->catalogueRoot.'/packages/core/modules/voice-message/src');
    catalogueManifest($this->catalogueRoot, 'forum', ['owns' => ['namespaces' => ['Chatom\\Forum\\'], 'paths' => ['packages/forum/src']]]);
    catalogueManifest($this->catalogueRoot, 'testkit', ['owns' => ['namespaces' => ['Chatom\\Testkit\\'], 'paths' => ['packages/testkit/src']]]);
    $catalogue = OwnersCatalogue::fromRoot($this->catalogueRoot);

    expect($catalogue->owners())->toBe(['core', 'forum', 'testkit', 'voice-message'])
        ->and($catalogue->sourceRoots()['forum'])->toBe($this->catalogueRoot.'/packages/forum/src')
        ->and($catalogue->ownerOfPath('packages/core/modules/voice-message/src/Probe.php'))->toBe('voice-message')
        ->and($catalogue->composerManifestOf('voice-message'))->toBe($this->catalogueRoot.'/packages/core/composer.json')
        ->and($catalogue->composerManifestOf('forum'))->toBe($this->catalogueRoot.'/packages/forum/composer.json');
});

test('catalogue rejects an owner declared by both sources', function (): void {
    catalogueManifest($this->catalogueRoot, 'core', ['owns' => [], 'owners' => ['poll' => []]]);
    catalogueManifest($this->catalogueRoot, 'poll', ['owns' => []]);

    expect(fn () => OwnersCatalogue::fromRoot($this->catalogueRoot))
        ->toThrow(InvalidArgumentException::class, 'duplicate owner [poll]');
});

test('catalogue rejects missing ownership for an existing package namespace', function (): void {
    catalogueManifest($this->catalogueRoot, 'core', ['owns' => []]);
    catalogueManifest($this->catalogueRoot, 'unclaimed', []);

    expect(fn () => OwnersCatalogue::fromRoot($this->catalogueRoot))
        ->toThrow(InvalidArgumentException::class, 'packages/unclaimed/composer.json');
});

test('legacy owners outside core do not substitute for package owns', function (): void {
    catalogueManifest($this->catalogueRoot, 'testkit', ['owners' => ['testkit' => []]]);

    expect(fn () => OwnersCatalogue::fromRoot($this->catalogueRoot))
        ->toThrow(InvalidArgumentException::class, 'Missing extra.chatom.owns');
});

test('catalogue fails closed when no ownership manifests exist', function (): void {
    expect(fn () => OwnersCatalogue::fromRoot($this->catalogueRoot))->toThrow(InvalidArgumentException::class);
});

test('api surface sees types in a package declared through owns', function (): void {
    catalogueManifest($this->catalogueRoot, 'example', ['owns' => ['namespaces' => ['CatalogueExample\\'], 'paths' => ['packages/example/src']]]);
    file_put_contents($this->catalogueRoot.'/packages/example/src/Example.php', '<?php namespace CatalogueExample; final class Example {}');

    expect(array_keys(ApiSurface::fromRoot($this->catalogueRoot)->types()))->toBe(['CatalogueExample\\Example']);
});
