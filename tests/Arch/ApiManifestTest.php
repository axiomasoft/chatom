<?php

declare(strict_types=1);

use Chatom\Tests\Arch\Support\ApiManifest;
use Chatom\Tests\Arch\Support\ApiManifestPlatform;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Arch\Support\OwnersCatalogue;
use Chatom\Tests\TestCase;
use Packman\DevTools\Gates\Runner\PackmanManifestReader;
use Packman\DevTools\Scanners\Surface\PhpApiDocument;
use Packman\DevTools\Scanners\Surface\SurfaceScanner;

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
    $config = (new PackmanManifestReader)->read($root);
    $scanner = new SurfaceScanner;
    $schemaPath = $root.'/schemas/php-api.schema.json';

    if (! is_file($schemaPath)) {
        $schemaPath = $root.'/vendor/axiomasoft/packman-devtools/resources/schemas/php-api.schema.json';
    }

    $observed = [];
    $expectedPaths = [];
    foreach ($config->packages as $package) {
        $slug = basename($package->path);
        $report = $scanner->scanPackage($package->name, $root.'/'.$package->path.'/src');
        expect($report->diagnostics)->toBe([], implode("\n", array_map(static fn ($d): string => $d->format(), $report->diagnostics)));

        $encoded = PhpApiDocument::encode($report);
        if (is_file($schemaPath)) {
            expect(PhpApiDocument::validateJsonAgainstSchema($encoded, $schemaPath))->toBe([]);
        }

        $path = $root.'/'.$package->path.'/resources/contracts/php-api.json';
        $expectedPaths[] = $path;
        $observed[$slug] = [
            'generated_sha256' => hash('sha256', $encoded),
            'published_sha256' => is_file($path) ? hash_file('sha256', $path) : null,
        ];

        if (getenv('CHATOM_UPDATE_API_MANIFEST') === '1') {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, $encoded);

            continue;
        }
        expect(is_file($path))->toBeTrue("Missing {$path}: run php vendor/bin/packman php-api --write")
            ->and((string) file_get_contents($path))->toBe($encoded);
    }

    ksort($observed);

    // No orphan manifest for a package that no longer has a surface.
    $present = [];
    foreach (OwnersCatalogue::repository()->directories('resources') as $resources) {
        array_push($present, ...(glob($resources.'/contracts/php-api.json') ?: []));
    }
    expect(array_values(array_diff($present, $expectedPaths)))->toBe([]);
    ConformanceProofControl::verify(
        'tests/Arch/ApiManifestTest.php::keeps every php-api.json manifest in sync with the code',
        'api-manifest/v1',
        [
            'manifests' => $observed,
            'orphans' => array_values(array_diff($present, $expectedPaths)),
            'matches' => array_filter($observed, static fn ($pair): bool => $pair['generated_sha256'] !== $pair['published_sha256']) === [],
            'outcome' => array_filter($observed, static fn ($pair): bool => $pair['generated_sha256'] !== $pair['published_sha256']) === [] ? 'accepted' : 'rejected',
            'diagnostic' => '',
        ],
    );
});

it('identifies package ownership below a parent directory also named packages', function (): void {
    $catalogue = OwnersCatalogue::repository();
    foreach ($catalogue->sourceRoots() as $unit => $source) {
        $file = '/home/owner/projects/packages/chatom/'.substr($source, strlen($catalogue->root) + 1).'/Probe.php';
        expect(ApiManifestPlatform::packageOfFile($file))->toBe($unit);
    }
});
