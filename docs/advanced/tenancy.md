---
title: Tenancy
description: Run chatom under stancl/tenancy, spatie/laravel-multitenancy or your own tenancy code through two neutral seams, TenantContext and SpaceSelector.
---

# Tenancy

<!-- source: packages/core/src/Spaces/Contracts/TenantContext.php, packages/core/src/Spaces/Contracts/SpaceSelector.php, packages/core/src/Spaces/Concerns/CapturesTenantContext.php, packages/core/src/Realtime/Internal/DefaultChannelNamer.php, packages/core/src/Spaces/Internal/ScopeResolver.php -->

chatom does not depend on a tenancy library. Your library initializes the tenant, switches the database connection and restores the tenant in queued jobs; chatom only asks which tenant is current, through `Chatom\Spaces\Contracts\TenantContext`, and keeps the data of two tenants apart where it shares infrastructure with them.

## Supported modes

| Mode | How |
| --- | --- |
| No tenancy | The default `NullTenantContext`; nothing changes. |
| Database per tenant | Your library switches the connection of the chatom spaces per tenant (stancl `DatabaseTenancyBootstrapper`, spatie `SwitchTenantDatabaseTask`); bind a `TenantContext`. |
| A tenant is a space | Declare one chatom space per tenant and pick it per request with a `SpaceSelector`. |

Shared tables with a tenant column are not supported in 1.0: every core table would need a tenant discriminator.

## What chatom does with the tenant

`TenantContext::current()` returns a `Chatom\Spaces\Data\TenantKey`, or `null` outside a tenant. chatom uses it in four places and nowhere else:

1. **Cache, lock and rate-limit keys** are `chatom:{namespace}:{tenant|central}:{digest}:{space}:…` (typing, slow mode, agent job uniqueness); an actor's online heartbeat is `chatom:online:{tenant|central}:{type}:{id}`. A key is never left without its tenant segment: outside a tenant it is `central`.
2. **Realtime channel names** start with `chatom.tenant.{tenant}.` inside a tenant, for example `chatom.tenant.acme.chatom.channel.{id}`; outside one they are unchanged. The JS client (`createChatomChat({ tenant })`) builds the same names with `channelName(channelId, space, tenant)` and `userChannelName(actor, tenant)`.
3. **Queued chatom jobs** remember the tenant they were dispatched in and check it first in `handle()`, after your library has restored the tenant and before they read anything. A job that runs in another tenant, or without its tenant, fails with `TenantContextMismatchException` (`stale_scope`). Jobs carry ids, never models, so a worker can unserialize them without the tenant's database. Plugin jobs can do the same with the `Chatom\Spaces\Concerns\CapturesTenantContext` trait.
4. **`chatom:about` and `chatom:doctor`** show the current tenant: the text report prints the key in brackets (`[acme]`) and `none` outside a tenant; `--json` gives the key or `null`.

A tenant key is opaque: never a model, a domain or a database name. A key outside `[A-Za-z0-9_:@-]` is written as `~` plus its unpadded base64url bytes in keys and channel names; in cache keys a tenant that is itself `central` or holds a `:` is written that way too, so it never shares a key with another tenant or the central context. `current()` must not initialize or switch tenancy and must not do I/O; chatom asks it again for every key, name and job, so nothing is kept from one tenant to the next.

The chatom configuration is the same for all tenants: definitions compile once per process. Maintenance commands (`chatom:relay`, `chatom:prune`, `chatom:repair`) work in the current context; run them per tenant with your library (for example `php artisan tenants:run chatom:relay`).

## Packman and Axiomasoft Tenant

Set `chatom.tenancy.context` to `Chatom\Spaces\PackmanTenantContext::class` when the host
binds `Packman\Context\Contracts\ContextResolverInterface`. For example, with
`Tenant\Runtime\RuntimeScopeResolver`, select `namespace: 'org'` to retain existing local keys.
The default qualified form includes the namespace and must fit Chatom's 128-byte limit.

The adapter reads the current scope for each operation. Explicit `global` and `system` scopes
map to central. A missing frame raises `ScopeUnavailableException`. Initialize the frame and
database connection before running HTTP handlers, polling the outbox or processing queued jobs.
Existing keys, subscriptions and queued work depend on a stable mapping.

Keep the frame active through the outermost transaction commit. Before each deferred stage,
Chatom checks the original tenant again. A mismatch skips that stage and reaches the operation
observer as an after-commit failure. The completed write remains committed.

## stancl/tenancy

```php class=illustrative
namespace App\Chat;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;

final readonly class StanclTenantContext implements TenantContext
{
    public function current(): ?TenantKey
    {
        if (! function_exists('tenancy') || ! tenancy()->initialized) {
            return null;
        }

        return TenantKey::from((string) tenant()->getTenantKey());
    }
}
```

Enable stancl's queue tenancy bootstrapper so a job runs in the tenant it was dispatched in. stancl's broadcasting bootstrappers prefix or separate channels themselves; with chatom's own prefix you need neither for chatom channels.

## spatie/laravel-multitenancy

```php class=illustrative
namespace App\Chat;

use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\TenantKey;
use Spatie\Multitenancy\Models\Tenant;

final readonly class SpatieTenantContext implements TenantContext
{
    public function current(): ?TenantKey
    {
        $tenant = Tenant::current();

        return $tenant === null ? null : TenantKey::from((string) $tenant->getKey());
    }
}
```

Make chatom's jobs tenant aware (`queues_are_tenant_aware_by_default`, or list them in `tenant_aware_jobs`) so spatie makes their tenant current before `handle()`.

## Binding

```php
// config/chatom.php
'tenancy' => [
    'context' => App\Chat\StanclTenantContext::class,
],
```

Then authorize the prefixed channels in `routes/channels.php`:

```php class=illustrative
use Chatom\Spaces\Data\TenantKey;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('chatom.tenant.{tenant}.chatom.channel.{channelId}', function ($user, string $tenant, string $channelId) {
    return tenant() !== null && $tenant === TenantKey::from((string) tenant()->getTenantKey())->segment() && App\Chat\Membership::isActive($user, $channelId);
});

// A channel of a space other than `default` carries its space: register this pattern as well.
Broadcast::channel('chatom.tenant.{tenant}.chatom.space.{space}.channel.{channelId}', function ($user, string $tenant, string $space, string $channelId) {
    return tenant() !== null && $tenant === TenantKey::from((string) tenant()->getTenantKey())->segment() && App\Chat\Membership::isActive($user, $channelId, $space);
});

// The private channel of an actor: `{actor}` is the canonical `type:id`.
Broadcast::channel('chatom.tenant.{tenant}.chatom.user.{actor}', function ($user, string $tenant, string $actor) {
    return tenant() !== null && $tenant === TenantKey::from((string) tenant()->getTenantKey())->segment() && $actor === 'user:'.$user->getKey();
});
```

To name realtime channels differently, bind your own `Chatom\Realtime\Contracts\ChannelNamer` instead.

## Choosing the space of a request

By default the `space` input of a request picks the space. Bind a `Chatom\Spaces\Contracts\SpaceSelector` to read it from a route parameter, a subdomain or a header:

```php class=illustrative
namespace App\Chat;

use Chatom\Spaces\Contracts\SpaceSelector;
use Illuminate\Http\Request;

final readonly class SubdomainSpaceSelector implements SpaceSelector
{
    public function select(Request $request): ?string
    {
        return explode('.', $request->getHost())[0] ?: null;
    }
}
```

```php
// config/chatom.php
'http' => [
    'space_selector' => App\Chat\SubdomainSpaceSelector::class,
],
```

`null` selects the default space. chatom still checks the id: a space that does not exist answers `404 unknown_space` and never falls back to the default space.
