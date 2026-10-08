# Roadmap

What the chatom **core** ships today — the chat domain, swappable drivers,
spaces, REST API, realtime broadcast and webhooks — is described in the
[CHANGELOG](CHANGELOG.md). This file tracks what is **not done yet**: the work
that remains.

> Working notes and the full build plan live in [`planning/`](planning/)
> (`chatom-build-plan.md`, `ui-sdk-plan.md`, `build-retrospective.md`, `draft/`).

## Documentation — in progress

- Full **English VitePress documentation** under `docs/` (a Russian translation
  follows after 1.0): getting started → installation → configuration → guides
  (every feature) → REST & events API reference → advanced examples. Aiming for
  complete coverage of the whole surface.

## Companion packages — not in core

- **UI / View SDK** — embeddable chat widget (launcher → popover → channel) and
  full-page chat, modelled on GetStream's React SDK. A framework-agnostic TS
  client (`@axiomasoft/chatom`) + framework adapters (Flutter later). Full design
  in [`planning/ui-sdk-plan.md`](planning/ui-sdk-plan.md).
  **Decided:** **Vue-first** (FlexCRM is Inertia + Vue3; React stays the
  reference blueprint and ships after Vue); monorepo group `packages/*/js` with pnpm workspace and npm
  scope `@axiomasoft/chatom[-<pkg>]`; widget delivery = **npm component first**, then a **Web
  Component** (Shadow DOM), iframe deferred. The two core gaps the plan flagged
  (live broadcast for mutations; attachments/search/mentions/pins endpoints) are
  now **closed in core** — the UI SDK is unblocked.
  **Status — tracer bullet shipped** (under `packages/*/js`): `@axiomasoft/chatom`
  (framework-agnostic TS — typed REST over all routes, realtime transport,
  normalized store, optimistic send, reconnect; 62 tests) + `@axiomasoft/chatom/vue`
  (composables + base components; 11 tests). **Remaining (U4+):** widget Shell
  (Popup / Page / Drawer), design tokens & theming (dark/light, cascade layers),
  typed component-override registry, full message anatomy (threads, actions,
  avatars), virtualization, i18n/RTL, Inertia SSR, the `@axiomasoft/chatom/widget` Web
  Component, Playwright e2e; then the React adapter.
- **chatom-botkit** — bridge adapter that registers botkit bot-agents as
  `Actor` members. The core already exposes the backend-agnostic seam
  (`Agent` / `AgentHandler` / agent registry); the bridge depends on both
  chatom and botkit (core never depends on botkit).
- **chatom/filament** — admin / dashboard console (separate package).

## Core enhancements — later

- **Threads v2** — the columns exist (`parent_id` / `thread_root_id` /
  `reply_count`); threaded behaviour, aggregation and UX are v2.
- **Polls** — likely a separate `chatom/polls` package.
- **Message-edit history** — `edited_at` + event today; a dedicated history table
  is optional (SaaS).
- **Opt-in scale levers** — PostgreSQL declarative partitioning of `messages`;
  broadcast / announcement channels without per-member rows.
- **Push** — a real FCM / APNs driver (Null today).

## Review follow-ups — small, optional

- Surface the `MessageRejectedException` reason as the machine-readable `error`
  code (today: `error: message_rejected`, reason in `message`). Affects every
  rejection response — do it as a deliberate, versioned contract change.
- Re-scope search hydration by channel id for future external scalar-id drivers
  (Manticore / Meilisearch).
- Build the attachment storage path from the resolved space rather than the raw
  space string.
- Add tests for per-space `storage` / `search` driver overrides.
- **(UI-driven)** Add `client_message_id` to the `message.created` broadcast
  payload (and consider `toOthers`) so the SDK's optimistic send reconciles with
  zero flicker even when the broadcast wins the race against the REST response.
- **(UI-driven)** Add a `selectMembers(channelId)` granular selector to
  `@axiomasoft/chatom`'s store so the Vue `useChannel` / `useReadReceipts` members
  reactivity is as granular as messages/typing (today they project whole-state).
- **(UI DX)** The `apps/playground` demo consumes `@axiomasoft/chatom/vue` via its built
  `dist`, so the Playwright e2e needs a `client`+`vue` build first. Either alias
  `@axiomasoft/chatom[/vue]` to their `src` in the playground Vite config (HMR on
  source, self-contained e2e) or add a workspace-level `pretest`/`e2e` build step.

## SaaS boundary — ChatomIo (out of core scope)

The core stays self-hostable on PostgreSQL. The hosted SaaS swaps implementations
without patching core: ScyllaDB message repository, Manticore search, RoadRunner
WebSocket transport, hosted push gateway, webhook-replay UI, AI moderation /
summaries, multi-tenant control plane, billing / MAU.

## Release

- Example app (Reverb + Vue).
- Packagist publish, version tags, contribution / governance docs.
