# Echo bot

A standalone Composer path example using Chatom's public Agent SPI. `Bot` implements `Agent`; `BotActorProvider` resolves the typed `bot` identity from its own table. `EchoBotPlugin` owns only the `bots` schema and registers a mention-triggered `EchoHandler`. Its service provider registers the plugin before definitions compile.

The host adds `BotActorProvider` and its human provider to `chatom.actors.providers`, maps `chatom.table_names.bots` to `bots`, and adds bots as channel members. The example fixture creates `users.id=1` and `bots.id=1`; they resolve to different actor models. Two bots mentioned by a human each send one `echo: <text>` reply. Bot-origin echoes do not retrigger either bot. Reply retries replay persisted messages.

```bash
COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install
composer test
```

The reusable `Chatom\Testkit\Scenarios\AgentScenario` also checks direct-channel policy, membership removal, rollback, draft/revise, depth limits, cache round trips, and queued trigger serialization. Tests use SQLite in memory. With an asynchronous queue connection, run a Laravel queue worker and use a shared cache for uniqueness.

The guide [Building a bot](../../docs/advanced/agents.md) walks through these files and covers
progressive replies, custom policies, origin allowlists, deterministic retry requirements and the
commit-to-queue delivery gap. [Testing plugins](../../docs/advanced/testing-plugins.md#testing-a-bot)
describes the `AgentScenario` that `tests/EchoBotTest.php` extends.
