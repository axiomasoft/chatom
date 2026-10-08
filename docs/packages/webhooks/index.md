---
title: Webhooks
---
<!-- Generated from packages/webhooks/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Webhooks

Install `axiomasoft/chatom-webhooks`, then provision its component for every space:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

Default-space migrations ship with the package. Other storage owners receive thin migrations through schema sync. Configure table names through `Space::tables()` or the default space's `chatom.table_names` overrides before migrating.

See [Webhooks & the outbox](/packages/webhooks/outbox-and-relay) for usage.
