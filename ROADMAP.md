# Roadmap

What chatom ships is described in the [CHANGELOG](CHANGELOG.md) and the [documentation](docs/index.md). This file lists work that comes **after** `1.0.0` and is not yet scheduled.

## Companion packages

- **UI kits** — virtualized message lists, i18n and RTL, and Inertia SSR for the Vue and React kits. The kits, theming tokens, the component-override registry and the widget already ship.
- **Bot bridge** — a package that registers external bot agents as `Actor` members on top of the core agent seam. Core never depends on it.
- **Admin console** — a Filament package for moderation and dashboards.

## Core enhancements

- **Threads v2** — threaded behaviour, aggregation and UX on top of the existing parent and thread-root columns.
- **Message-edit history** — a dedicated history table, optional.
- **Opt-in scale levers** — PostgreSQL declarative partitioning of messages, broadcast and announcement channels without per-member rows.
- **Push** — real FCM and APNs drivers.
- **Search engines** — Manticore and Meilisearch drivers with channel-scoped hydration.
- **Rejection codes** — surface the `MessageRejectedException` reason as a machine-readable error code, as a deliberate and versioned contract change.

## Release

- Packagist and npm publication, tags and the first public release notes.
