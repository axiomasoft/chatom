<?php

declare(strict_types=1);

use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Tests\Consumers\Tenancy\SpatieTenantContext;
use Chatom\Tests\Consumers\Tenancy\StanclTenantContext;
use Chatom\Tests\TestCase;
use Spatie\Multitenancy\Models\Tenant;

require_once __DIR__.'/Stubs/libraries.php';

uses(TestCase::class);

/**
 * The docs recipes for stancl/tenancy and spatie/laravel-multitenancy bound as `chatom.tenancy.context` (dev-only
 * consumer fixture, O2.8): the library's current tenant reaches the cache keys, the channel names and the queued jobs.
 */
afterEach(function (): void {
    tenancy()->initialized = false;
    tenancy()->tenant = null;
    Tenant::$current = null;
});

/** @return array<string, array{class-string<TenantContext>, Closure(?string): void}> */
dataset('tenancy libraries', [
    'stancl/tenancy' => [StanclTenantContext::class, static function (?string $tenant): void {
        tenancy()->initialized = $tenant !== null;
        tenancy()->tenant = $tenant;
    }],
    'spatie/laravel-multitenancy' => [SpatieTenantContext::class, static function (?string $tenant): void {
        Tenant::$current = $tenant === null ? null : new Tenant($tenant);
    }],
]);

it('reaches the cache keys, channel names and queued jobs through the recipe', function (string $context, Closure $initialize): void {
    ChatomConfig::set('chatom.tenancy.context', $context);
    $observe = static function () {
        $job = new ReauthorizeScopedWork(['space' => 'default', 'actor_id' => 'user:1', 'definition_digest' => app(ScopeResolver::class)->digest(), 'channel_id' => null, 'object_id' => null]);

        return [
            app(ScopeResolver::class)->tenantSegment(),
            app(ChannelNamer::class)->channel(SpaceId::from('default'), '1'),
            $job->chatomTenant,
            $job,
        ];
    };

    $initialize('acme');
    [$segmentA, $channelA, $capturedA, $jobA] = $observe();
    $initialize('globex');
    [$segmentB, $channelB] = $observe();
    $initialize(null);
    [$central, $channelCentral] = $observe();

    expect(app(TenantContext::class))->toBeInstanceOf($context)
        ->and([$segmentA, $segmentB, $central])->toBe(['acme', 'globex', 'central'])
        ->and([$channelA, $channelB, $channelCentral])->toBe(['chatom.tenant.acme.chatom.channel.1', 'chatom.tenant.globex.chatom.channel.1', 'chatom.channel.1'])
        ->and($capturedA)->toBe('acme');

    $job = unserialize(serialize($jobA));
    $initialize('globex');
    expect(fn () => app()->call([$job, 'handle']))->toThrow(TenantContextMismatchException::class);
})->with('tenancy libraries');
