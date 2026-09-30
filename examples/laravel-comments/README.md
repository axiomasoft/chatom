# Laravel comments reference

Packed-install comments journey for a fresh Laravel app. Tests under
`tests/Consumers/Laravel/` own setup and assertions. This directory is the
readable consumer surface: public contracts, space providers and one stage.

The stage uses the public operation API; see [Operation pipelines](../../../docs/advanced/pipelines.md) for phase rules and the generated core graph.

Until Packagist publication, require the engine from a Composer **artifact**
repository of the P09 candidate zips. Do not use a `path` or VCS repository
that points at this monorepo.

```sh
composer config repositories.chatom artifact /path/to/var/consumer-artifacts
composer require axiomasoft/chatom:0.1.0
php artisan chatom:install --force --no-interaction
php artisan chatom:space:migrations site_a
php artisan chatom:space:migrations site_b
php artisan migrate --force --no-interaction
php artisan config:cache
php artisan route:cache
php artisan chatom:doctor --format=json
```

Optional infrastructure (Redis, a queue worker, WebSocket) stays absent.
Default drivers are `null` broadcast/storage/search/push and `array` presence.

Copy the `app/` tree into the application and register `CommentsServiceProvider`
in `bootstrap/providers.php`. The provider lists the space FQCNs in
`config('chatom.spaces')`, adds `HeaderActorProvider` to `chatom.actors.providers`,
and registers the `site_a` / `site_b` SQLite connections used by UX03.

Built-in channel types are `messaging`, `team`, and `support`. Quick-start
snippets that still said `group` were wrong; the comments fixture uses
`messaging`.
