<?php

declare(strict_types=1);

use Chatom\ChatomServiceProvider;
use Chatom\Forum\ForumServiceProvider;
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
    }
    expect($surfaces[1])->toBe($surfaces[0]);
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
    $before = file_get_contents($host->base.'/routes/executions');
    expect(HttpHost::names($host))->toContain('chatom.counter');
    $host->probe();
    expect(file_get_contents($host->base.'/routes/executions'))->toBe($before);
    expect(HttpHost::dispatch($host, '/api/v1/chatom/counter', '--authenticated')['status'])->toBe(200);
    $hits = file_get_contents($host->base.'/routes/controller-hits');
    HttpHost::configure($host, ['disabled_groups' => ['acme.counter.api']]);
    expect(HttpHost::dispatch($host, '/api/v1/chatom/counter', '--authenticated')['status'])->toBe(404)
        ->and(file_get_contents($host->base.'/routes/controller-hits'))->toBe($hits);
    unlink($host->base.'/routes/counter.php');
    expect(fn () => HttpHost::names($host))->toThrow(RuntimeException::class, 'HTTP_UNKNOWN_DISABLED_GROUP acme.counter.api');
});

it('preserves actual tenant-before-actor dispatch and rejects unsafe host priority cold and cached', function (): void {
    $host = HttpHost::create('http-cache-tenant', ['middleware' => [TenantInitializer::class]]);
    foreach ([false, true] as $cached) {
        if ($cached) {
            $host->artisan('route:cache');
        }
        expect(HttpHost::dispatch($host, '/api/v1/chatom/forum/topics')['status'])->toBe(403)
            ->and(HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--tenant=tenant-a')['status'])->toBe(401);
        $bad = HttpHost::dispatch($host, '/api/v1/chatom/forum/topics', '--tenant=tenant-a', '--bad-priority');
        expect($bad['status'])->toBe(500)->and($bad['diagnostic'])->toContain('HTTP_CONTEXT_ORDER');
    }
});
