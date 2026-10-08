---
layout: home

hero:
  name: chatom
  text: Embeddable chat for Laravel
  tagline: A transport-agnostic chat domain core — channels, members and messages — that other products build on. MIT, self-hosted, headless.
  actions:
    - theme: brand
      text: Get started
      link: /getting-started/introduction
    - theme: alt
      text: Quick start
      link: /getting-started/quick-start
    - theme: alt
      text: View on GitHub
      link: https://github.com/axiomasoft/chatom

features:
  - icon: 🧩
    title: Spaces — isolated chat modules
    details: Embed many independent chats in one app. Each space has its own table map, model map, id strategy, feature flags, channel type and per-space overrides for policy, pipeline and drivers.
    link: /concepts/spaces
    linkText: Learn about spaces
  - icon: 🔌
    title: Swappable drivers
    details: Broadcast, Storage, Search, Push and Presence are all interfaces. Run on the bundled defaults or swap in your own implementation — no core patching required.
    link: /reference/drivers
    linkText: Drivers reference
  - icon: ⚡
    title: Realtime broadcasting
    details: Message creation and every mutation — edits, deletes, reactions, membership and read state — broadcast after-commit and space-aware over a swappable BroadcastDriver.
    link: /packages/broadcasting/
    linkText: Broadcasting guide
  - icon: 📡
    title: Webhooks & transactional outbox
    details: At-least-once delivery with an outbox lives in the delivery companion (axiomasoft/chatom-delivery), not in a core-only install. The historical operator page still describes relay.
    link: /packages/webhooks/outbox-and-relay
    linkText: Webhooks (historical)
  - icon: 🪪
    title: Headless identity
    details: No bundled users table. Plug in your own model via Actor and a ActorProvider, plus an agnostic agent / bot seam (Agent, AgentHandler) for automated members.
    link: /concepts/members-and-grants
    linkText: Members & grants
  - icon: 🌐
    title: REST API out of the box
    details: A complete REST surface — thin controllers, FormRequests, Resources and a clean domain-exception → HTTP status mapping — ready to drive any frontend.
    link: /reference/rest-api
    linkText: REST API reference
---
