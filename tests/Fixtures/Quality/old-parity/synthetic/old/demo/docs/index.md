---
title: Demo
---

# Demo

## Widgets

| Contribution | Value |
| --- | --- |
| command | `acme:demo:run` |

- A widget keeps the kind it was made with.
- [Guide](/guide)

**No widget changes its name after it is made.** The name is read-only.

Publish the configuration with `php artisan vendor:publish --tag=acme-demo-config`; run `php artisan queue:work` for queued widgets.

## See also

- The [guide](/guide) for booting the kernel.
