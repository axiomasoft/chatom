---
title: Core adapters
description: Broadcasting, presence and search ship inside axiomasoft/chatom — drivers are always installed, HTTP endpoints are opt-in.
---
<!-- Generated from packages/core/docs/index.md by scripts/docs/sync-package-docs.php. Edit the source. -->

# Core adapters

`axiomasoft/chatom` registers the realtime, presence and search drivers itself. Nothing to install and no provider to list in `bootstrap/providers.php`: the host chooses a driver by name in `chatom.drivers.*`, and exposes the optional HTTP endpoints with `chatom.route.endpoints`.

| Adapter | Drivers | Endpoint group |
| --- | --- | --- |
| [Realtime broadcasting](/packages/core/broadcasting) | `echo`, `redis` (`chatom.drivers.broadcast`) | none |
| [Read receipts, typing & presence](/packages/core/presence) | `cache`, `redis` (`chatom.drivers.presence`) | `presence`, `typing` |
| [Search](/packages/core/search) | `database` (`chatom.drivers.search`) | `search` |

```php
// config/chatom.php
'route' => ['endpoints' => ['presence', 'typing', 'search']],
```

The default is an empty list: no presence, typing or search route exists until a group is listed. Rebuild `route:cache` after a change.
