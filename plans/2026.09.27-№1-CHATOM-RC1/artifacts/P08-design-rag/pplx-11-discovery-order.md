# pplx-11-discovery-order

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Laravel package discovery service provider registration order deterministic? composer installed packages order extra.laravel.providers, dont-discover, implications for plugin registration order
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

Short answer: Laravel's package-discovery order is deterministic for a given generated package manifest, but it is not a supported ordering contract for coordinating plugins. Don't rely on Composer dependency order or package names to ensure one plugin provider runs before another.

In Laravel 11–13, discovery writes discovered providers into bootstrap/cache/packages.php; providers load in groups: framework, discovered packages, application (bootstrap/providers.php). extra.laravel.providers has no dependency or priority field. Repeatable in one install state; not a reliable cross-install contract (dependency changes, Composer metadata/order, regenerating the manifest can change positions). dont-discover filters; it does not express ordering.

Implications: plugin behaviour depending on provider order is brittle. Prefer: central orchestrator applying an explicit dependency graph; explicit app ordering via dont-discover + bootstrap/providers.php; order-independent contracts (bind in register(), resolve later); explicit dependency declaration validated by the plugin system.

Sources: 1. https://laravel.com/framework/docs/packages
