# chatom

Embeddable, transport-agnostic Laravel chat domain core — **panels, channels, members and messages** — that other products build on. MIT, self-hosted, headless.

- **Panels** — isolated chat modules: many independent chats in one app, each with its own table map, model map, id strategy, feature flags, channel type and per-panel overrides (policy, pipeline, drivers).
- **Swappable drivers** — Broadcast, Storage, Search, Push and Presence are interfaces; run on the bundled defaults or plug in your own without patching the core.
- **Realtime** — after-commit, panel-aware broadcasting plus a transactional webhook outbox (HMAC-SHA256, retries, dead-letter, auto-disable).
- **Headless identity** — no bundled users table; plug your model in via `Chatable` + a `UserResolver`, with an agnostic agent/bot seam.
- **REST API out of the box** — thin controllers, FormRequests, Resources and a clean domain-exception → HTTP status mapping.

## Documentation

Full bilingual documentation lives in [`docs/`](docs/) (VitePress):

- **English** — start at [`docs/guide/introduction.md`](docs/guide/introduction.md)
- **Русский** — начните с [`docs/ru/guide/introduction.md`](docs/ru/guide/introduction.md)

It covers the guide (installation, configuration, quick start), core concepts (channels & messages, members/roles/grants, panels), features (reactions/pins/mentions, attachments & search, read receipts/typing/presence), realtime (broadcasting, webhooks & outbox), the reference (drivers, REST API, events & console commands) and advanced extension points.

### Run the docs locally

```bash
cd docs
npm install
npm run docs:dev      # dev server with hot reload
# npm run docs:build  # production build into .vitepress/dist
# npm run docs:preview
```

## License

MIT. See [`composer.json`](composer.json).
