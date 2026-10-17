<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiManifest;
use Chatom\Tests\Arch\Support\ApiManifestPlatform;
use Chatom\Tests\Arch\Support\ApiSurface;
use Chatom\Tests\TestCase;

uses(TestCase::class);

final class ApiManifestSignatureProbe
{
    public static function implicit(): self
    {
        return new self;
    }

    public static function explicit(): ApiManifestSignatureProbe
    {
        return new self;
    }

    public function accept(self $other, ?self $maybe = null, ?ApiManifestSignatureProbe $named = null): void {}
}

it('preserves declared self separately from an explicit class return across PHP versions', function (): void {
    expect(ApiManifest::signature(new ReflectionMethod(ApiManifestSignatureProbe::class, 'implicit')))
        ->toBe('static implicit(): \\self')
        ->and(ApiManifest::signature(new ReflectionMethod(ApiManifestSignatureProbe::class, 'explicit')))
        ->toBe('static explicit(): \\ApiManifestSignatureProbe')
        ->and(ApiManifest::signature(new ReflectionMethod(ApiManifestSignatureProbe::class, 'accept')))
        ->toBe('accept(\\self $other, ?\\self $maybe = null, ?\\ApiManifestSignatureProbe $named = null): void');
});

it('keeps every php-api.json manifest in sync with the code', function (): void {
    $root = dirname(__DIR__, 2);
    // The harness switches the optional adapters on; the manifest records the shipped defaults (the routes stay booted).
    $this->app['config']->set('chatom.route.endpoints', []);
    $this->app['config']->set('chatom.drivers.presence', 'array');
    $this->app['config']->set('chatom.drivers.search', 'null');
    $surface = ApiSurface::fromRoot($root);
    $manifests = (new ApiManifest($surface))->build(ApiManifestPlatform::collect($this->app, $root));

    foreach ($manifests as $package => $manifest) {
        $path = ApiManifest::path($root, $package);
        $encoded = ApiManifest::encode($manifest);

        if (getenv('CHATOM_UPDATE_API_MANIFEST') === '1') {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $encoded);

            continue;
        }
        expect(is_file($path))->toBeTrue("Missing {$path}: run php scripts/generate-api-manifest.php")
            ->and((string) file_get_contents($path))->toBe($encoded);
    }
    // No orphan manifest for a package that no longer has a surface.
    $expected = array_map(static fn (string $p): string => ApiManifest::path($root, $p), array_keys($manifests));
    $present = [...glob($root.'/packages/*/resources/contracts/php-api.json') ?: [], ...glob($root.'/packages/core/modules/*/resources/contracts/php-api.json') ?: []];
    expect(array_values(array_diff($present, $expected)))->toBe([]);
});

it('identifies package ownership below a parent directory also named packages', function (): void {
    expect(ApiManifestPlatform::packageOfFile('/home/owner/projects/packages/chatom/packages/core/src/Chatom.php'))->toBe('core')
        ->and(ApiManifestPlatform::packageOfFile('/home/owner/projects/packages/chatom/packages/voice-message/src/VoiceMessageServiceProvider.php'))->toBe('voice-message')
        ->and(ApiManifestPlatform::packageOfFile('/home/owner/projects/packages/chatom/packages/core/modules/poll/src/PollPlugin.php'))->toBe('poll');
});
