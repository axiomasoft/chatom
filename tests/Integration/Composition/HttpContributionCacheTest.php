<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
use Chatom\Tests\Arch\Support\ConformanceProofControl;
use Chatom\Tests\Support\Bootstrap\HostApplication;
use Chatom\Tests\Support\Http\HttpHost;
use Chatom\Tests\Support\Http\HttpHostProvider;
use Chatom\Tests\Support\Http\TenantInitializer;
use Illuminate\Filesystem\Filesystem;

pest()->group('database-free');

afterEach(function (): void {
    foreach (glob(dirname(__DIR__, 3).'/'.HostApplication::ROOT.'/http-cache-*-'.getmypid()) ?: [] as $directory) {
        (new Filesystem)->deleteDirectory($directory);
    }
});

it('keeps cold cached routes middleware and dispatch equivalent under provider permutations', function (): void {
    $surfaces = [];
    $proof = [];
    foreach ([[ChatomServiceProvider::class, ForumServiceProvider::class], [ForumServiceProvider::class, ChatomServiceProvider::class]] as $i => $providers) {
        $host = HttpHost::create('http-cache-permutation-'.$i);
        $others = array_values(array_diff(HostApplication::packageProviders(dirname(__DIR__, 3)), $providers));
        file_put_contents($host->base.'/bootstrap/providers.php', '<?php return '.var_export([...$providers, ...$others, HttpHostProvider::class], true).';');
        $surface = static fn (array $routes): array => array_values(array_filter($routes, static fn (array $route): bool => str_starts_with($route['name'] ?? '', 'chatom.')));
        $cold = $surface(json_decode($host->artisan('route:list', '--json'), true, flags: JSON_THROW_ON_ERROR));
        $metadata = HttpHost::dispatch($host, '/', '--metadata');
        $dispatch = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics');
        expect($dispatch['status'])->toBe(401);
        $host->artisan('chatom:optimize');
        $host->artisan('route:cache');
        $cached = $surface(json_decode($host->artisan('route:list', '--json'), true, flags: JSON_THROW_ON_ERROR));
        expect($cached)->toBe($cold)->and(HttpHost::dispatch($host, '/api/v1/chatom/forum/topics'))->toBe($dispatch)
            ->and(HttpHost::dispatch($host, '/', '--metadata'))->toBe($metadata);
        $surfaces[] = [$cached, $metadata];
        $proof['permutation-'.$i] = ['providers' => array_map(static fn (string $provider): string => class_basename($provider), $providers),
            'cold_route_count' => count($cold), 'cold_sha256' => hash('sha256', json_encode($cold, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'cached_sha256' => hash('sha256', json_encode($cached, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'metadata_route_count' => count($metadata['routes']), 'metadata_sha256' => hash('sha256', json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            'dispatch_status' => $dispatch['status'], 'dispatch_body' => $dispatch['body'] ?? null];
    }
    expect($surfaces[1])->toBe($surfaces[0]);
    ConformanceProofControl::verify('tests/Integration/Composition/HttpContributionCacheTest.php::keeps cold cached routes middleware and dispatch equivalent under provider permutations', 'http-cache-equivalence/v1', [
        ...$proof, 'outcome' => $surfaces[1] === $surfaces[0] ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('rebuilds changed config and definitions into a new correct route cache', function (): void {
    $host = HttpHost::create('http-cache-rebuild');
    $host->artisan('chatom:optimize');
    $host->artisan('route:cache');
    HttpHost::configure($host, ['disabled_groups' => ['chatom.forum.api']]);
    $host->artisan('chatom:optimize');
    expect(HttpHost::dispatch($host, '/api/v1/chatom/forum/topics')['status'])->toBe(404);
    $host->artisan('route:cache');
    expect(HttpHost::names($host))->not->toContain('chatom.forum.topics.index')->toContain('chatom.messages.index');
});

it('never executes contribution files at cached boot and detects a stale uninstalled group', function (): void {
    $host = HttpHost::create('http-cache-counter');
    file_put_contents($host->base.'/routes/counter.php', '<?php file_put_contents(__DIR__."/executions", "loaded\\n", FILE_APPEND); Illuminate\\Support\\Facades\\Route::get("counter", [\\Chatom\\Tests\\Support\\Http\\HttpCounterController::class, "index"])->name("counter");');
    $host->artisan('chatom:optimize');
    $host->artisan('route:cache');
    $proofObservations = [];
    $before = file_get_contents($host->base.'/routes/executions');
    expect(HttpHost::names($host))->toContain('chatom.counter');
    $host->probe();
    $after = file_get_contents($host->base.'/routes/executions');
    expect($after)->toBe($before);
    $enabled = HttpHost::dispatch($host, '/api/v1/chatom/counter', '--authenticated');
    expect($enabled['status'])->toBe(200);
    $hits = file_get_contents($host->base.'/routes/controller-hits');
    HttpHost::configure($host, ['disabled_groups' => ['acme.counter.api']]);
    $disabled = HttpHost::dispatch($host, '/api/v1/chatom/counter', '--authenticated');
    $hitsAfter = file_get_contents($host->base.'/routes/controller-hits');
    expect($disabled['status'])->toBe(404)
        ->and($hitsAfter)->toBe($hits);
    unlink($host->base.'/routes/counter.php');
    expect(ConformanceProofControl::observeException(fn () => HttpHost::names($host), $proofObservations, 'stale-group'))->toThrow(RuntimeException::class, 'HTTP_UNKNOWN_DISABLED_GROUP acme.counter.api');
    ConformanceProofControl::verify('tests/Integration/Composition/HttpContributionCacheTest.php::never executes contribution files at cached boot and detects a stale uninstalled group', 'http-cache-stale-group/v1', [
        'executions_before_boot' => substr_count((string) $before, "loaded\n"), 'executions_after_boot' => substr_count((string) $after, "loaded\n"),
        'enabled_status' => $enabled['status'], 'controller_hits_enabled' => substr_count((string) $hits, "hit\n"),
        'disabled_status' => $disabled['status'], 'controller_hits_disabled' => substr_count((string) $hitsAfter, "hit\n"),
        'stale_group' => ['class' => $proofObservations['stale-group']['class'], 'has_group_code' => str_contains($proofObservations['stale-group']['message'], 'HTTP_UNKNOWN_DISABLED_GROUP acme.counter.api')],
        'outcome' => $after === $before && $disabled['status'] === 404 ? 'accepted' : 'rejected', 'diagnostic' => '',
    ]);
});

it('preserves actual tenant-before-actor dispatch and rejects unsafe host priority cold and cached', function (): void {
    $host = HttpHost::create('http-cache-tenant', ['middleware' => [TenantInitializer::class]]);
    $proof = [];
    foreach ([false, true] as $cached) {
        if ($cached) {
            $host->artisan('route:cache');
        }
        $noTenant = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics');
        $tenant = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--tenant=tenant-a');
        expect($noTenant['status'])->toBe(403)
            ->and($tenant['status'])->toBe(401);
        $bad = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--tenant=tenant-a', '--bad-priority');
        expect($bad['status'])->toBe(500)->and($bad['diagnostic'])->toContain('HTTP_CONTEXT_ORDER');
        $proof[$cached ? 'cached' : 'cold'] = ['no_tenant_status' => $noTenant['status'], 'tenant_status' => $tenant['status'],
            'bad_priority_status' => $bad['status'], 'bad_priority_diagnostic' => $bad['diagnostic']];
    }
    ConformanceProofControl::verify('tests/Integration/Composition/HttpContributionCacheTest.php::preserves actual tenant-before-actor dispatch and rejects unsafe host priority cold and cached', 'http-cache-tenant-priority/v1', [
        ...$proof, 'outcome' => $proof['cold']['bad_priority_status'] === 500 && $proof['cached']['bad_priority_status'] === 500 ? 'rejected' : 'accepted',
        'diagnostic' => implode("\n", array_unique([$proof['cold']['bad_priority_diagnostic'], $proof['cached']['bad_priority_diagnostic']])),
    ]);
});
