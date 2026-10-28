# External badge plugin example

This package is unpublished. It demonstrates a plugin that uses only Chatom's classified API/SPI,
with an inline `acme.badge` v2 node (v1 `label` upgrades to `title`), a per-space award table,
validation/project/after-commit stages, an in-process `BadgeAwarded` event, a protected read route
and a Vue renderer. Award rows record the send-time title; editing the document does not re-award it.

The complete new extension path is `acme.badge.award`: protected POST `badges/{id}` →
readonly `AwardBadgeCommand` → Authorize/Lock/Reauthorize/Persist → `BadgeAwardedFact` →
Project → Record (`IntegrationEvents` + `DeliveryWriter`) → common relay →
`BadgeNotificationHandler`. The integration family `acme.badge.awarded.integration` is
separate from the unchanged process event. A required receipt policy replays identical
commands and rejects changed intent; there is no core Internal import.

Set `services.acme_badge.url` to a trusted HTTPS notification endpoint and
`services.acme_badge.revision=badge-notifications-v1`. The endpoint must deduplicate
`Idempotency-Key`. No badge worker or delivery table exists: schedule the existing
`php artisan chatom:relay --central` (initialize tenants and use `--expect-tenant` for tenant hosts).
Delivery is at least once; an accepted HTTP request followed by a lost acknowledgement may repeat.

The append-only `2026_10_29_000002_create_badge_projection` step adds the owned read
projection. `BadgeAwardsRebuilder` inspects without writes and reconstructs deleted/stale
`badge_award_projection` rows from authoritative `badge_awards`. Repeated repair does not
alter awards/delivery rows or repeat notifications. Disabling/removing the plugin retains
physical data; deliberate uninstall follows the component registry lifecycle.

Focused executable contracts (from this directory, after `composer install`):

```sh
/usr/bin/php8.4 vendor/bin/pest tests/BadgeDurableOperationTest.php
/usr/bin/php8.4 vendor/bin/pest tests/BadgeRepairContractTest.php
```

These cover rollback after Persist/Record, shared-event privacy, receipt conflict/replay,
lost wake/ack, stable receiver deduplication, no network in the producer transaction,
repair idempotence and an installed consumer's declared public dependencies. The original
node path remains as a smaller process-observation example; mandatory notification uses the new operation.

It also implements the driver and data contracts a third party may supply, each with parameter names
of its own (core calls Implement methods positionally): an `acme_badges` message contributor, the
`acme` search/broadcast/push drivers (`chatom.drivers.<kind> = acme`) and the `PRJ-ACME-BADGE-AWARDS`
repair projection with a bounded `--scan`. `BadgeMediaServiceProvider` (not auto-discovered) adds
`BadgeMediaPlugin`, a provider of message files and an image probe that replaces the attachments
module; install one or the other. `tests/ImplementersTest.php` drives every slot from core, with host
doubles for `ChannelNamer`, `TenantContext`, `SpaceSelector` and a second space in `tests/Implementers`.

From the monorepo:

```sh
cd examples/acme-badge
COMPOSER_ROOT_VERSION=1.0.0 composer install
composer test
cd ../..
pnpm install
pnpm --filter @acme/chatom-badge test
pnpm --filter @acme/chatom-badge typecheck
CONSUMER_ROW_ID=cell-php84-l13-sqlite-acme-badge bash scripts/test-consumer-install.sh
```

For a local Laravel application, declare copied Composer path repositories for `packages/core`
and this directory (set both versions to `1.0.0`, `symlink: false`), then require
`acme/chatom-badge:1.0.0`. Laravel discovers its provider. Run `chatom:schema:sync`, `migrate`
and `chatom:schema:doctor`. SQLite reports catalog definitions it cannot prove as `unverified`;
the consumer checks zero structural drift without hiding those findings.

In Vue, import `badge` from `@acme/chatom-badge/vue` and pass `badge()` to `createChatom({ plugins })`.
The npm exports here point at source for workspace use. Compile JS/types and replace these exports
before publishing a real package.

The guide [Writing a plugin](../../docs/advanced/plugins.md#walkthrough-the-acme-badge-plugin) walks
through this package file by file; [Testing plugins](../../docs/advanced/testing-plugins.md) explains
the contract suites that its `tests/` and `js/badge.test.ts` use. The same guide holds the reference
for the contracts, version policy, disable behavior and the checklist for reporting a missing SPI.
