---
layout: home

hero:
  name: chatom
  text: Embeddable chat for Laravel
  tagline: A transport-agnostic chat domain core — channels, members and messages — that other products build on. MIT, self-hosted, headless.
  actions:
    - theme: brand
      text: Get started
      link: /guide/introduction
    - theme: alt
      text: Quick start
      link: /guide/quick-start
    - theme: alt
      text: View on GitHub
      link: https://github.com/axioma-studio/chatom

features:
  - icon: 🧩
    title: Panels — isolated chat modules
    details: Embed many independent chats in one app. Each panel has its own table map, model map, id strategy, feature flags, channel type and per-panel overrides for policy, pipeline and drivers.
    link: /concepts/panels
    linkText: Learn about panels
  - icon: 🔌
    title: Swappable drivers
    details: Broadcast, Storage, Search, Push and Presence are all interfaces. Run on the bundled defaults or swap in your own implementation — no core patching required.
    link: /reference/drivers
    linkText: Drivers reference
  - icon: ⚡
    title: Realtime broadcasting
    details: Message creation and every mutation — edits, deletes, reactions, membership and read state — broadcast after-commit and panel-aware over a swappable BroadcastDriver.
    link: /realtime/broadcasting
    linkText: Broadcasting guide
  - icon: 📡
    title: Webhooks & transactional outbox
    details: At-least-once delivery with an outbox lives in the delivery companion (axioma-studio/chatom-delivery), not in a core-only install. The historical operator page still describes relay.
    link: /realtime/webhooks
    linkText: Webhooks (historical)
  - icon: 🪪
    title: Headless identity
    details: No bundled users table. Plug in your own model via Chatable and a UserResolver, plus an agnostic agent / bot seam (ChatAgent, AgentHandler) for automated participants.
    link: /concepts/members-and-grants
    linkText: Members & grants
  - icon: 🌐
    title: REST API out of the box
    details: A complete REST surface — thin controllers, FormRequests, Resources and a clean domain-exception → HTTP status mapping — ready to drive any frontend.
    link: /reference/rest-api
    linkText: REST API reference
---
