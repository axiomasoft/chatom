# P03 source register

Bounded Laravel lifecycle / config-cache facts for P03.1. Perplexity was used only
to locate official pages; each adopted row is checked against the primary document.

Checked: 2026-09-23.

| ID | Source | Status | Version / date | Access | Serves | Notes |
|:--|:--|:--|:--|:--|:--|:--|
| P03-S01 | [Laravel 12 Configuration](https://laravel.com/docs/12.x/configuration) | D | 12.x | 2026-09-23 WebFetch ok | CH-206, D05, config:cache | `env()` only inside config files after cache; `config:cache` serializes option values. Compilation must not require a live database. |
| P03-S02 | [Laravel 12 Packages](https://laravel.com/docs/12.x/packages#configuration) | D | 12.x | 2026-09-23 WebFetch ok | D05, chatom.php | “You should not define closures in your configuration files. They cannot be serialized correctly when users execute the `config:cache` Artisan command.” |
| P01-S03 | [Laravel 12 Service Container](https://laravel.com/docs/12.x/container) | D | 12.x | P01.1 | D07, singleton snapshot | Registries stay container singletons; nested isolation is P03.2, not `scoped`. |

Octane / long-lived workers: a compiled singleton is retained until the worker reloads. P03.1 identifies a generation with `RuntimeDefinitions::$digest`; it does not pick an Octane primitive.
