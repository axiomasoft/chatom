<?php

declare(strict_types=1);

use Chatom\Authorization\Internal\Jobs\ReauthorizeScopedWork;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Exceptions\TenantContextMismatchException;
use Chatom\Spaces\Internal\ScopeResolver;
use Chatom\Spaces\PackmanTenantContext;
use Chatom\Tests\Consumers\Tenancy\SpatieTenantContext;
use Chatom\Tests\Consumers\Tenancy\StanclTenantContext;
use Chatom\Tests\TestCase;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Spatie\Multitenancy\Models\Tenant;

require_once __DIR__.'/Stubs/libraries.php';

uses(TestCase::class);

/**
 * The docs recipes for Packman, stancl and spatie bound as `chatom.tenancy.context` (dev-only
 * consumer fixture): the library's current tenant reaches the cache keys, the channel names and the queued jobs.
 */
beforeEach(function (): void {
    app()->singleton(TestScopeResolver::class);
    app()->alias(TestScopeResolver::class, ContextResolverInterface::class);
});

afterEach(function (): void {
    tenancy()->initialized = false;
    tenancy()->tenant = null;
    Tenant::$current = null;
});

/** @return array<string, array{class-string<TenantContext>, Closure(?string): void}> */
dataset('tenancy libraries', [
    'packman' => [PackmanTenantContext::class, static function (?string $tenant): void {
        app(TestScopeResolver::class)->scope = new ScopeRef($tenant ?? 'global');
    }],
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

it('refuses to capture a central job when the configured host has no active frame', function (): void {
    expect(fn () => app(PackmanTenantContext::class)->current())->toThrow(ScopeUnavailableException::class);

    app(TestScopeResolver::class)->scope = new class implements ContextScopeInterface
    {
        public function id(): string
        {
            return '';
        }
    };
    expect(fn () => app(PackmanTenantContext::class)->current())->toThrow(ScopeUnavailableException::class);

    foreach (['global', 'system'] as $central) {
        app(TestScopeResolver::class)->scope = new ScopeRef($central);
        expect(app(PackmanTenantContext::class)->current())->toBeNull();
    }
    foreach (['0', '007'] as $opaque) {
        app(TestScopeResolver::class)->scope = new ScopeRef($opaque);
        expect(app(PackmanTenantContext::class)->current()?->value)->toBe($opaque);
    }
});

final class TestScopeResolver implements ContextResolverInterface
{
    public ?ContextScopeInterface $scope = null;

    public function current(): ?ContextScopeInterface
    {
        return $this->scope;
    }
}
