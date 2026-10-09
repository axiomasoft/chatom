---
title: Add a space
description: Scaffold, register and migrate a new space so a domain entity of your application gets its own isolated chat tables.
---

# Add a space

<!-- source: packages/core/src/Spaces/Internal/Console/MakeSpaceCommand.php, packages/core/src/Schema/Internal/Console, packages/core/config/chatom.php -->

A [space](/concepts/spaces) is an isolated chat inside your application, with its own tables, models, id strategy and overrides. Use it when a domain entity — a task, an order, a ticket — should have a chat whose messages never mix with other chats. This page is the short task list; the model behind it is in [Spaces](/concepts/spaces).

## Steps

1. Generate the space provider and its models. `crm_tasks` is the space id; `--host` is the model the chat belongs to.

   ```sh
   php artisan chatom:make-space crm_tasks --host="App\Models\Task" --prefix=crm_chat --id=ulid
   ```

   The provider is written to `app/Chatom/Spaces/` and one model per entity to `app/Chatom/Models/`. The command changes neither the config nor the database. Use `--no-members` for a member-less space and `--force` to overwrite files.

2. Register the provider in `config/chatom.php`.

   ```php class=illustrative
   'spaces' => [
       App\Chatom\Spaces\CrmTasksChatSpace::class,
   ],
   ```

3. Review the provider. It is your file. Its `space()` method configures the space with the `Space` builder: `idStrategy()`, `tablePrefix()`, `models()`, `connection()`, `channelType()`, `channelTypes()`, `features()`, `drivers()` and `policies()`.

   ::: warning Model map keys in 1.0.0-rc.1
   The `models()` map is keyed by entity: `channel`, `member`, `message`, `reaction`, `pin` and `mention`. The scaffold of `1.0.0-rc.1` writes plural keys (`channels`, `members`, …), which are ignored, so the space silently falls back to the default models and tables. Change the keys to the singular form before you create the first channel. `chatom:doctor` does not detect the mismatch; check that the first channel lands in `<prefix>_channels`.
   :::

4. Write the migrations for the space and run them.

   ```sh
   php artisan chatom:schema:sync --space=crm_tasks
   php artisan migrate
   ```

   Existing migration files are never overwritten. Check the result with `php artisan chatom:schema:status` and `php artisan chatom:doctor --space=crm_tasks`.

5. Use the space by passing its id to a command:

   ```php class=illustrative
   use Chatom\Channels\Data\CreateChannel;
   use Chatom\Facades\Chatom;
   use Chatom\Spaces\Data\SpaceId;

   $space = SpaceId::from('crm_tasks');
   $channel = Chatom::channels()->create(new CreateChannel(
       type: 'messaging',
       createdBy: $userRef,
       space: $space,
       name: 'Task #4711',
   ));
   ```

   Over REST, send the `space` query parameter.

## Things to decide

| Decision | Where | Note |
| --- | --- | --- |
| Table prefix | `--prefix`, default `<name>_chat` | A space that owns its storage needs its own prefix. |
| Id strategy | `--id`, default `chatom.ids.default` | `uuid7`, `ulid` or `bigint`. Deterministic direct channels need a uuid strategy. |
| Database connection | the provider's `connection()` | Writes, receipts and outbox rows of the space use it and its transaction. |
| Extra columns | your own follow-up migration | The generated migration stays canonical; add custom columns in a separate one. |

For several spaces on different connections and what isolation they give, see [Multi-space](/advanced/multi-space).

## Related

- [Schema commands](/operations/schema)
- [Configuration](/reference/configuration)
