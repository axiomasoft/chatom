---
layout: home

hero:
  name: chatom
  text: Self-hosted chat engine for Laravel
  tagline: Channels, members and messages as a typed PHP API and a REST API, in your own database. Bring your own users, transport and UI.
  image:
    src: /logo.png
    alt: chatom
  actions:
    - theme: brand
      text: Get started
      link: /getting-started/introduction
    - theme: alt
      text: Quick start
      link: /getting-started/quick-start
    - theme: alt
      text: Comparison
      link: /comparison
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
    link: /packages/core/broadcasting
    linkText: Broadcasting guide
  - icon: 📡
    title: Webhooks and transactional outbox
    details: At-least-once delivery from the transactional outbox. Core stages the events; the optional axiomasoft/chatom-webhooks package signs, retries and redrives them.
    link: /packages/webhooks/outbox-and-relay
    linkText: Webhooks
  - icon: 🪪
    title: Headless identity
    details: No bundled users table. Any model that implements Actor can be a member; an ActorProvider adds bots and other actor tables, and Agent/DurableAgentHandler drive automated members.
    link: /concepts/members-and-grants
    linkText: Members and grants
  - icon: 🌐
    title: REST API out of the box
    details: Channels, members, messages, reactions, pins, mentions and read state over REST, with RFC 9457 problem+json errors and a TypeScript client.
    link: /reference/rest-api
    linkText: REST API reference
---
