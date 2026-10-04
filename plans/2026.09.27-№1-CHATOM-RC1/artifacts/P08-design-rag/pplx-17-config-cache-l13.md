# pplx-17-config-cache-l13

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Laravel config:cache requires serializable config no closures; Laravel container tagged services order; Laravel 13 release date and breaking changes relevant to package service providers
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

- config:cache requires values exportable via var_export; closures in config break it; keep data and class names in config, create callables in providers. mergeConfigFrom() merges only the first level.
- Container::tagged() yields services in tag registration order, lazily make()-ing each on iteration. Don't rely on order from random package/file traversal; sort explicitly.
- Laravel 13 released 17 March 2026; requires PHP 8.3–8.5. Package-relevant: cache store/repository contract adds touch($key,$seconds); contract additions on Dispatcher, ResponseFactory, MustVerifyEmail, Queue; $container->call() with nullable class param default null now stays null when unbound; Manager::extend() callback is now bound to the manager instance; don't put closures in published config. Package discovery still via extra.laravel.providers. CSRF middleware renamed PreventRequestForgery; cache/redis/session default prefixes changed. Cache unserialize protection: serializable_classes false by default.

Sources: 1. https://laravel.com/framework/docs/13.x/packages 2. laravel/framework Container.php (88dd075) 3. https://laravel.com/framework/docs/releases 4. https://laravel.com/framework/docs/13.x/upgrade 5. https://laravel.com/framework/docs/13.x/container
