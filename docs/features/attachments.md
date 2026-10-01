---
title: Attachments
---

# Attachments

Install `axiomasoft/chatom-attachments`, then provision its component for every space:

```sh
php artisan chatom:schema:sync
php artisan migrate
```

Default-space migrations ship with the package. Other storage owners receive thin migrations through schema sync. Configure table names through `Space::tables()` or the default space's `chatom.table_names` overrides before migrating.

See [Attachments](/features/attachments-and-search) for usage.
