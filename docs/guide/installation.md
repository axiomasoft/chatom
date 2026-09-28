---
title: Installation
release_truth: mixed
---

# Installation

Install chatom into an existing Laravel application with Composer, then run a single first-run command that publishes the config, picks a primary-key strategy, and runs the migrations. chatom is **headless** — it never owns your users table, so the only wiring you add is implementing the [`Chatable`](#step-3-make-your-user-chatable-headless-identity) contract on your actor model. Current versus illustrative claims: [Release truth](/reference/release-truth).

[[toc]]

## Requirements

| Requirement | Constraint |
| --- | --- |
| PHP | 8.4 or 8.5 (`^8.4`) |
| Laravel | 12 or 13 (`illuminate/*` `^12.0\|^13.0`) |
| Database | PostgreSQL 17/18 primary; MySQL 8.4/9.7 supported; SQLite 3.45+ dev-only; MariaDB unsupported |

On MySQL, installing the forum schema requires `CREATE TRIGGER` permission. Its self-parent guards use insert/update triggers to preserve `ON DELETE SET NULL`. With binary logging enabled, the database administrator must also permit trigger creation under the server's binary-log policy (for example, `log_bin_trust_function_creators`). The disposable CI database enables this setting for tests.

The platform source of truth is [support-matrix.json](../support-matrix.json). Node 22 or 24 is used for the TypeScript clients.

The engine's runtime dependencies are declared in `packages/core/composer.json`: Laravel and Illuminate components, Carbon, Ramsey UUID, Symfony HttpFoundation and the required PHP extensions. It has no dependency on companion packages.

::: tip Database choice
The schema is built portably (`$table->json(...)` for the `settings`, `reaction_summary`, `meta` and the optional `extra_data` escape-hatch columns), which maps to `json` on PostgreSQL and to a JSON/`text` column on SQLite. Postgres is the primary production target; SQLite is dev-only and is what the package's own test suite runs on (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`).
:::

## Step 1 — Require the package

For the current release candidate, permit RC dependencies (internal package edges use `self.version`):

```sh
composer config minimum-stability RC
composer config prefer-stable true
```

Set this before requiring a companion or the full metapackage. Install `axiomasoft/chatom-full:1.0.0-rc.1` for core, attachments, webhooks, broadcasting and presence. Search, forum, poll and voice are separate installs with names `axiomasoft/chatom-search`, `axiomasoft/chatom-forum`, `axiomasoft/chatom-poll` and `axiomasoft/chatom-voice-message`. Forum and voice also require attachments. See [Package structure](/architecture/structure) for the graph.

The current engine version is `1.0.0-rc.1`.

```sh chatom-claim=INST-ENGINE-REQUIRE
composer require axiomasoft/chatom
```

The service provider `Chatom\ChatomServiceProvider` is auto-discovered (registered under `extra.laravel.providers` in the package's `composer.json`), so there is nothing to add to `bootstrap/providers.php`.

## Step 2 — Run the installer

```sh
php artisan chatom:install
```

`chatom:install` is the friendly first-run command. It performs four steps, in order:

1. **Publishes the config** — the `chatom-config` tag copies `config/chatom.php` into your app.
2. **Publishes the base migrations** — the `chatom-migrations` tag copies the **engine** default-panel migrations into `database/migrations/`.
3. **Asks for the primary-key strategy** — `uuid7`, `ulid`, or `bigint` (see [Primary-key strategy](#primary-key-strategy)). The choice is written to your `.env` as `CHATOM_ID_STRATEGY=...` (idempotently — an existing line is replaced in place, otherwise appended; if `.env` is missing it just tells you the line to add).
4. **Runs the migrations** — prompts `Run migrations now?` (default **yes**). Decline to defer, and run `php artisan migrate` yourself when ready.

It then prints the next-step hints for embedding a domain chat via [panels](/concepts/panels).

### `--force`

```sh
php artisan chatom:install --force
```

Overwrites already-published files (config and migrations). Without it, existing files are left untouched.

### Example session

```
   INFO  Installing chatom.

  Published [chatom-config] ............................................ DONE
  Published [chatom-migrations] ........................................ DONE

 ┌ Primary key strategy? ───────────────────────────────────────┐
 │ › ● uuid7                                                     │
 │   ○ ulid                                                      │
 │   ○ bigint                                                    │
 └──────────────────────────────────────────────────────────────┘

   INFO  Using the [uuid7] id strategy by default.

  Set CHATOM_ID_STRATEGY=uuid7 in .env ................................. DONE

 ┌ Run migrations now? ─────────────────────────────────────────┐
 │ Yes                                                          │
 └──────────────────────────────────────────────────────────────┘

   INFO  chatom installed.

  Next steps:
    - Embed a domain chat: php artisan chatom:make-panel <name> --host=App\Models\YourModel
    - Then register the panel and run php artisan chatom:panel:migrations <name>
```

::: tip Migrations are also loaded from the package
chatom calls `loadMigrationsFrom(...)` on its own migration directory in `boot()`, so migrations run even if you never publish them. Publishing (what `chatom:install` does) is what lets you **edit** them — e.g. to change table names or columns. Re-running `php artisan migrate` after publish will not double-create tables, because published files replace the package-loaded ones by name.
:::

## Step 3 — Make your user Chatable (headless identity)

chatom does not own authentication or a users table. Any model that should send or receive messages implements the `Chatom\Actors\Contracts\Chatable` contract:

```php chatom-claim=EXT-CHATABLE-SNIPPET class=illustrative
namespace App\Models;

use Chatom\Actors\Contracts\Chatable;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable implements Chatable
{
    public function getChatomId(): string|int
    {
        return $this->getKey();
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return $this->avatar_url; // or null
    }
}
```

That is the entire identity seam — three methods. A user, a bot, or a guest can all be `Chatable`.

## Step 4 — Resolve the acting user for the REST API

If you use chatom's bundled REST API, every protected route runs the `chatom.user` middleware, which resolves the acting `Chatable` and stashes it on the request. An unresolved actor on a protected route is a hard **401** (`{"error": "unauthenticated", ...}`) — the access layer never falls through to a null sender.

::: code-group

```php [Default — guard's user]
// No configuration needed.
// AuthUserResolver resolves the acting Chatable from the active
// auth guard whenever the authenticated user implements Chatable.
// (resolveById uses chatom.user.model — see below.)
```

```php [Custom — bind a UserResolver]
namespace App\Chat;

use Chatom\Actors\Contracts\Chatable;
use Chatom\Actors\Contracts\UserResolver;
use Illuminate\Http\Request;

final class TokenUserResolver implements UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable
    {
        // e.g. read a bearer token / API key and return your Chatable
        return $request->user(); // when it implements Chatable
    }

    public function resolveById(string|int $id): ?Chatable
    {
        return \App\Models\User::query()->find($id);
    }
}
```

:::

Point chatom at your resolver via env (read by `config('chatom.user.resolver')`):

```dotenv
# Custom acting-user resolution (FQCN of your UserResolver)
CHATOM_USER_RESOLVER="App\Chat\TokenUserResolver"

# Chatable model used to resolve an actor by id (defaults to none).
# AuthUserResolver::resolveById() returns null unless this is set.
CHATOM_USER_MODEL="App\Models\User"
```

When `CHATOM_USER_RESOLVER` is unset, chatom uses the bundled `AuthUserResolver`, which returns the guard's authenticated user when it implements `Chatable`.

::: warning Pure-domain / no-REST use
If you call the domain services directly (e.g. `Chatom::messages()->send(...)`) instead of the REST API, you pass the `Chatable` actor in yourself and **no** `UserResolver` is needed — the middleware and resolver only exist for the HTTP access layer.
:::

## Publish tags

`chatom:install` wraps `vendor:publish`. You can run the tags individually at any time:

| Tag | Publishes | Destination |
| --- | --- | --- |
| `chatom-config` | `config/chatom.php` | `config/chatom.php` |
| `chatom-migrations` | engine default-panel migrations | `database/migrations/` |

```sh
# Config only
php artisan vendor:publish --tag=chatom-config

# Migrations only
php artisan vendor:publish --tag=chatom-migrations

# Overwrite already-published files
php artisan vendor:publish --tag=chatom-config --force
```

The published **engine** migrations create the default-panel core tables: `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_pins`, `chatom_mentions`, plus follow-up alters (`receipts`, `audit_records`, revisions, roster index). All table names are configurable in `config/chatom.php` under `table_names.*`.

`chatom_outbox` belongs to core and is present in a core-only install. `chatom_attachments` belongs to `axiomasoft/chatom-attachments`; `chatom_webhook_endpoints` and `chatom_webhook_deliveries` belong to `axiomasoft/chatom-webhooks`. Companions install their own migrations.

## Primary-key strategy

chatom does not hardcode a key type — it is chosen at runtime from config, so each [panel](/concepts/panels) can use its own. The installer asks for the **default** strategy and writes it to `CHATOM_ID_STRATEGY`:

| Strategy | Key type | Notes |
| --- | --- | --- |
| `uuid7` | UUIDv7 string | **Default.** Time-ordered, sortable, distributed-friendly. |
| `ulid` | ULID string | Lexicographically sortable string id. |
| `bigint` | auto-increment | Classic integer primary keys. |

```dotenv
# Default primary-key strategy: uuid7 | ulid | bigint
CHATOM_ID_STRATEGY=uuid7
```

::: warning Pick before you migrate
The strategy determines the primary-key **column type** in the schema, so choose it before running migrations. Changing it after tables exist requires a schema migration. If you skip the installer's strategy prompt or it cannot write `.env`, set `CHATOM_ID_STRATEGY` yourself (or edit `chatom.ids.default` in the published config) before `php artisan migrate`.
:::

## Verify the install

```sh
# Config landed
php artisan config:show chatom

# Tables created
php artisan migrate:status
```

## Next steps

- [Configuration](./configuration) — routes, drivers, presence, pagination, webhooks and the full config reference.
- [Quick start](./quick-start) — create a channel and send your first message.
- [Glossary](./glossary) — Panel, Actor, Membership, Viewer.
- [Diagnosis](./diagnosis) / [Recovery](./recovery) — `chatom:doctor` and dry-run repair.
- [Panels](/concepts/panels) — embed isolated chat modules with `php artisan chatom:make-panel` and `php artisan chatom:panel:migrations`.
- [REST API reference](/reference/rest-api) — the bundled HTTP surface and the `chatom.user` middleware.
