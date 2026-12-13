---
title: Installation
---

# Installation

Install chatom into an existing Laravel application with Composer, then run a single first-run command that publishes the config, picks a primary-key strategy, and runs the migrations. chatom is **headless** — it never owns your users table, so the only wiring you add is implementing the [`Actor`](#step-3-make-your-user-actor-headless-identity) contract on your actor model.

[[toc]]

## Requirements

| Requirement | Constraint |
| --- | --- |
| PHP | 8.4–8.6 (`>=8.4 <8.7`) |
| Laravel | 13 (`illuminate/*` `^13.0`) |
| Database | PostgreSQL 18 primary; MySQL 9.7 supported; SQLite 3.45+ dev-only; MariaDB unsupported |

On MySQL, installing the forum schema requires `CREATE TRIGGER` permission. Its self-parent guards use insert/update triggers to preserve `ON DELETE SET NULL`. With binary logging enabled, the database administrator must also permit trigger creation under the server's binary-log policy (for example, `log_bin_trust_function_creators`). The disposable CI database enables this setting for tests.

The platform source of truth is [support-matrix.json](../support-matrix.json). Node 26 is used for the TypeScript clients.

The engine's runtime dependencies are declared in `packages/core/composer.json`: Laravel and Illuminate components, Carbon, Ramsey UUID, Symfony HttpFoundation and the required PHP nodes. It has no dependency on companion packages.

::: tip Database choice
The schema is built portably (`$table->json(...)` for columns such as `settings`, `content`, `reaction_summary` and the optional `extra_data` escape hatch), which maps to `json` on PostgreSQL and MySQL and to a `text` column on SQLite. Postgres is the primary production target; SQLite is dev-only and is what the package's own test suite runs on (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`).
:::

## Step 1 — Require the package

Install core first. Broadcasting, presence, search, REST and the agent SPI are part of
`axiomasoft/chatom`; the presence, typing and search HTTP endpoints stay off until
`chatom.route.endpoints` lists their group (`presence`, `typing`, `search`). Packages start at `1.0.0` and evolve independently;
feature packages require core `^1.0`. See [Package structure](/architecture/structure) for the graph.

```sh chatom-claim=INST-ENGINE-REQUIRE
composer require axiomasoft/chatom
```

The service provider `Chatom\ChatomServiceProvider` is auto-discovered (registered under `extra.laravel.providers` in the package's `composer.json`), so there is nothing to add to `bootstrap/providers.php`.

Feature packages register themselves once installed, for example `composer require axiomasoft/chatom-attachments`. To switch an installed package off, use `extra.laravel.dont-discover` or `chatom.plugins.disabled`, and run `config:cache` and `route:cache` again after a change. See [Installing and removing packages](/advanced/plugins#installing-and-removing-packages).

### Add a feature

Install the Composer package for server behavior and the npm package when you use its frontend:

| Feature | Composer | npm |
| --- | --- | --- |
| Core client, Vue, React, widget | `composer require axiomasoft/chatom` | `npm install @axiomasoft/chatom` |
| Attachments | `composer require axiomasoft/chatom-attachments` | `npm install @axiomasoft/chatom @axiomasoft/chatom-attachments` |
| Polls | `composer require axiomasoft/chatom-poll` | `npm install @axiomasoft/chatom @axiomasoft/chatom-poll` |
| Voice messages | `composer require axiomasoft/chatom-voice-message` | `npm install @axiomasoft/chatom @axiomasoft/chatom-voice-message` |
| Webhooks | `composer require axiomasoft/chatom-webhooks` | No npm package |
| Forum | `composer require axiomasoft/chatom-forum` | `npm install @axiomasoft/chatom @axiomasoft/chatom-forum` |
| Testkit (dev only) | `composer require --dev axiomasoft/chatom-testkit` | `npm install --save-dev @axiomasoft/chatom @axiomasoft/chatom-testkit` |

Frontend packages use core as a peer. Install Vue or React and React DOM for the adapter you use;
forum supports Vue only. Import feature renderers from their own packages, such as
`@axiomasoft/chatom-poll/vue` or `@axiomasoft/chatom-attachments/react`, and import that
adapter's `style.css` once. Core's Vue and React kits share one stylesheet,
`@axiomasoft/chatom/vue/style.css`. See [Frontend kits](/guides/frontend) and each [package guide](/architecture/structure#package-composition).

Composer checks each package's platform requirements: attachments needs `ext-ctype` and
`ext-fileinfo`; webhooks needs `ext-curl`; voice-message needs `ext-fileinfo` and
`symfony/process`, and its probe uses the server's `ffprobe` and `ffmpeg` binaries.
Forum and voice-message use core's file SPI without requiring the attachments package.
For the supplied upload implementation, install `axiomasoft/chatom-attachments`; forum files
also need a file model and the space feature enabled, as described in the
[forum guide](/packages/forum/#files-in-the-forum-space).

After adding a feature to an existing installation, provision its schema:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

For a new installation, continue with the installer below. Testkit belongs in development
dependencies; its [guide](/packages/testkit/) lists the framework testing peers.

## Step 2 — Run the installer

```sh
php artisan chatom:install
```

`chatom:install` is the friendly first-run command. It performs four steps, in order:

1. **Publishes the config** — the `chatom-config` tag copies `config/chatom.php` into your app.
2. **Asks for the primary-key strategy** — `uuid7`, `ulid`, or `bigint` (see [Primary-key strategy](#primary-key-strategy)). The choice is written to your `.env` as `CHATOM_ID_STRATEGY=...` (idempotently — an existing line is replaced in place, otherwise appended; if `.env` is missing it just tells you the line to add).
3. **Writes the migrations of your other spaces** — it calls `chatom:schema:sync` (see [Schema commands](/operations/schema)). Default-space migrations ship in the packages and are not published.
4. **Runs the migrations** — prompts `Run migrations now?` (default **yes**). Decline to defer, and run `php artisan migrate` yourself when ready.

It then prints the next-step hints for embedding a domain chat via [spaces](/concepts/spaces).

### `--force`

```sh
php artisan chatom:install --force
```

Overwrites the published config. Without it, existing files are left untouched.

### Example session

```
   INFO  Installing chatom.

  Published [chatom-config] ............................................ DONE

 ┌ Primary key strategy? ───────────────────────────────────────┐
 │ › ● uuid7                                                     │
 │   ○ ulid                                                      │
 │   ○ bigint                                                    │
 └──────────────────────────────────────────────────────────────┘

   INFO  Using the [uuid7] id strategy by default.

  Set CHATOM_ID_STRATEGY=uuid7 in .env ................................. DONE

   INFO  Wrote 0 migration files, 10 already up to date.

 ┌ Run migrations now? ─────────────────────────────────────────┐
 │ Yes                                                          │
 └──────────────────────────────────────────────────────────────┘

   INFO  Running migrations.
   …

   INFO  chatom installed.

Next steps:
 - Embed a domain chat: php artisan chatom:make-space <name> --host=App\Models\YourModel
 - Then register the space and run php artisan chatom:schema:sync --space=<name>
 - After adding a space or a chatom package: php artisan chatom:schema:sync && php artisan migrate
```

The `Wrote ... migration files` line is the `chatom:schema:sync` summary; the counts depend on the installed packages and spaces (`chatom:schema:sync --json` prints them as JSON). With `--no-interaction` the strategy defaults to `uuid7` and the migration prompt takes its default, so the migrations run.

::: tip Migrations are loaded from the packages
chatom calls `loadMigrationsFrom(...)` on its own migration directories in `boot()` and on the directory `chatom:schema:sync` writes to, so there is nothing to publish. After adding a space or a chatom package run `php artisan chatom:schema:sync && php artisan migrate`.
:::

## Step 3 — Make your user Actor (headless identity)

chatom does not own authentication or a users table. Any model that should send or receive messages implements the `Chatom\Actors\Contracts\Actor` contract:

```php chatom-claim=EXT-ACTOR-SNIPPET class=illustrative
namespace App\Models;

use Chatom\Actors\Contracts\Actor;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable implements Actor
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

That is the entire identity seam — three methods. A user, a bot, or a guest can all be `Actor`.

## Step 4 — Resolve the acting user for the REST API

If you use chatom's bundled REST API, every protected route runs the `chatom.user` middleware, which resolves the acting `Actor` and stashes it on the request. An unresolved actor on a protected route is a hard **401** (`application/problem+json`, `code: unauthenticated`) — the access layer never falls through to a null sender. See [REST wire contract](/reference/rest-wire) for error bodies and actor identities.

::: code-group

```php [Default — guard's user]
// No configuration needed.
// EloquentUserProvider resolves the acting Actor from the active
// auth guard and resolves ids through chatom.actors.user_model.
```

```php [Custom — bind a ActorProvider]
namespace App\Chat;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorProvider;
use Chatom\Actors\Enums\ActorKind;
use Illuminate\Http\Request;

final class TokenActorProvider implements ActorProvider
{
    public function type(): string { return 'user'; }

    public function kind(): ActorKind { return ActorKind::Human; }

    public function resolveMany(array $ids): array
    {
        return \App\Models\User::query()->whereKey($ids)->get()
            ->mapWithKeys(fn (Actor $actor) => [(string) $actor->getChatomId() => $actor])
            ->all();
    }

    public function recognizes(Actor $actor): bool
    {
        return $actor instanceof \App\Models\User;
    }

    public function fromRequest(Request $request): ?Actor
    {
        return $request->user() instanceof Actor ? $request->user() : null;
    }
}
```

:::

Register the provider in the published config:

```php
'actors' => [
    'providers' => [\App\Chat\TokenActorProvider::class],
    'user_model' => \App\Models\User::class,
    'default_type' => 'user',
],
```

When `actors.providers` is empty, chatom uses the bundled `EloquentUserProvider` with the authenticated guard user and `actors.user_model`.

::: warning Pure-domain / no-REST use
The PHP Application API uses `ActorRef` values and resolves them through `ActorDirectory`, so every referenced type needs a registered provider.
:::

## Publish tags

`chatom:install` wraps `vendor:publish`. You can run the tags individually at any time:

| Tag | Publishes | Destination |
| --- | --- | --- |
| `chatom-config` | `config/chatom.php` | `config/chatom.php` |

```sh
# Config only
php artisan vendor:publish --tag=chatom-config

# Overwrite already-published files
php artisan vendor:publish --tag=chatom-config --force
```

The engine's migrations (loaded from the package, not published) create the default-space core tables: `chatom_space_state`, `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_pins`, `chatom_mentions`, `chatom_receipts`, `chatom_outbox`, `chatom_outbox_deliveries`, `chatom_message_hides`, `chatom_agent_reply_slots`, `chatom_agent_reply_changes`, `chatom_audit_records` and the `chatom_schema_registry` ledger of applied schema steps. Default-space table names can be overridden in `config/chatom.php` under `table_names`, keyed by the logical table name (`channels`, `members`, `messages`, …, `audit_records`); an unknown key fails at boot. Set overrides before the first migration.

::: warning Two key vocabularies
`table_names` is keyed by plural logical table names, while the `models` map (here and in a space's `models()`) is keyed by singular entities (`channel`, `member`, `message`, `reaction`, `pin`, `mention`, `receipt`, `outbox`).
:::

`chatom_attachments` belongs to `axiomasoft/chatom-attachments`; `chatom_webhook_endpoints` and `chatom_webhook_deliveries` belong to `axiomasoft/chatom-webhooks`. Feature packages install their own migrations.

## Primary-key strategy

chatom does not hardcode a key type — it is chosen at runtime from config, so each [space](/concepts/spaces) can use its own. The installer asks for the **default** strategy and writes it to `CHATOM_ID_STRATEGY`:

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

- [Configuration](/reference/configuration) — routes, drivers, presence, pagination, webhooks and the full config reference.
- [Quick start](/getting-started/quick-start) — create a channel and send your first message.
- [Glossary](/concepts/glossary) — Space, Actor, Membership, Viewer.
- [Diagnosis](/operations/diagnosis) / [Recovery](/operations/recovery) — `chatom:doctor` and dry-run repair.
- [Spaces](/concepts/spaces) — embed isolated chat modules with `php artisan chatom:make-space` and `php artisan chatom:schema:sync`.
- [REST API reference](/reference/rest-api) — the bundled HTTP surface and the `chatom.user` middleware.
