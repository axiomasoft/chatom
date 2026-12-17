---
title: Frontend kits and widget
description: Build a chat interface with the @axiomasoft/chatom client — the headless facade, the Vue and React kits, and the embeddable web component.
---

# Frontend kits and widget

<!-- source: packages/core/package.json, packages/core/js/core/index.ts, packages/core/js/core/chat.ts, packages/core/js/vue/index.ts, packages/core/js/vue/plugin.ts, packages/core/js/react/index.ts, packages/core/js/react/context.tsx, packages/core/js/widget/index.ts, packages/core/js/widget/config.ts -->

chatom ships its user interface as one npm package, `@axiomasoft/chatom`. It has four entry points, from the most flexible to the quickest:

| Entry point | You get | Use it when |
| --- | --- | --- |
| `@axiomasoft/chatom` | The REST client and the headless reactive chat: store, realtime, optimistic sends, reconnect. No UI. | You build your own interface or use another framework. |
| `@axiomasoft/chatom/vue` | Vue 3 composables and base components. | Your app uses Vue. |
| `@axiomasoft/chatom/react` | React hooks and base components. | Your app uses React. |
| `@axiomasoft/chatom/widget` | A self-contained `<chatom-widget>` element. | You want a chat on a page with no build step. |

The package is ESM-only and needs Node 26 for tooling. Install it once:

```sh
npm install @axiomasoft/chatom
```

The backend is a running chatom installation with the REST API. For live updates also set up broadcasting, as in [Realtime and webhooks](/guides/realtime-and-webhooks).

## 1. Create the headless chat

Every kit sits on the same object, `ChatomChat`. Create one per signed-in actor:

```ts
import { createChatomChat, createChatomClient } from "@axiomasoft/chatom";

const client = createChatomClient({
  baseUrl: "https://app.test/api/v1/chatom",
  auth: { Authorization: `Bearer ${token}` },
});

export const chat = createChatomChat({ client, userId: "1" });
chat.connect();
```

Without a `transport` the chat works over REST only: it loads and sends, but nothing arrives live. Pass `transport: new LaravelEchoTransport(echo)` to add realtime. The client keeps a normalized store, applies incoming events to it, sends optimistically with a `client_message_id`, and reconciles after a reconnect. `auth` can be a record or a function that returns headers, so a token can be refreshed.

`setUser()` changes the UI actor identifier and private subscription; it does not change HTTP credentials or clear data already in the store. When switching accounts, disconnect the old chat and create a new client and chat with a fresh store for the new credentials. Keep the old store and its in-flight requests separate from the new session.

You can already use `chat` without any UI kit:

```ts
const channel = chat.channel(channelId);
const { messages } = await channel.watch();

messages.subscribe((list) => render(list));
channel.send("Hello");
```

## 2. Vue

Provide the chat once, then use the components or the composables.

```ts
// main.ts
import { createApp } from "vue";
import { ChatomPlugin } from "@axiomasoft/chatom/vue";
import "@axiomasoft/chatom/vue/style.css";
import App from "./App.vue";
import { chat } from "./chat";

createApp(App).use(ChatomPlugin, { chat }).mount("#app");
```

```vue
<!-- App.vue -->
<script setup lang="ts">
import { ref } from "vue";
import { ChannelList, ChannelView } from "@axiomasoft/chatom/vue";

const active = ref<string | undefined>();
</script>

<template>
  <ChannelList :active-channel-id="active" @select="(c) => (active = c.id)" />
  <ChannelView v-if="active" :channel-id="active" />
</template>
```

To scope the chat to a subtree instead of the whole app, wrap it in `<ChatProvider :chat="chat">`. The composables (`useChannels`, `useChannel`, `useMessages`, `useSendMessage`, `useTyping`, `usePresence`, `useReactions`, `useReadReceipts`, `useMessageActions`; plus `useAttachments` from `@axiomasoft/chatom-attachments/vue`) give you the data when you want your own markup. You can replace any base component through the override registry (`provideComponents`).

## 3. React

```tsx
import { ChannelList, ChannelView, ChatomProvider } from "@axiomasoft/chatom/react";
import "@axiomasoft/chatom/vue/style.css";
import { useState } from "react";
import { chat } from "./chat";

export function Chat() {
  const [active, setActive] = useState<string>();

  return (
    <ChatomProvider chat={chat}>
      <ChannelList activeChannelId={active} onSelect={(c) => setActive(c.id)} />
      {active && <ChannelView channelId={active} />}
    </ChatomProvider>
  );
}
```

The React kit ships no CSS of its own; it reuses the stylesheet of the Vue kit, which you import once. Hooks (`useChannels`, `useChannel`, `useMessages`, `useSendMessage` and the rest) mirror the Vue composables.

Author resolvers receive both `nameFor(id, actor)` and `avatarFor(id, actor)`, where `actor` is the full `{ type, id }` identity. Existing resolvers that take only `id` still work. Use the second argument when users and agents can share an id.

`channels.watch()` loads every channel page. For paginated search, call `client.channels.searchPage(channelId, { q, cursor })` and pass `page.meta.next_cursor` into the next request. `client.search()` and `client.channels.search()` retain their array results. Reaction controls seed their selection from `viewer_state.own_reactions`; presence controls fetch the current online actors and follow live changes.

The built-in plain-text edit preserves document nodes and text marks when a change stays within text. Editing a mention, an extension fallback or a block boundary requires a rich-text editor; the plain editor rejects that change before sending a request. Hosts with a rich editor can supply an updated `content` document through `client.messages.edit()`.

## 4. Message content and plugin nodes

Message bodies are [documents](/concepts/documents-and-nodes). Both kits render them with `ChatomContent`, which walks the node tree. A node from a plugin, such as a poll, needs a renderer; without one the kit shows the node's fallback text.

For the poll example, install the server package and its frontend package:

```sh
composer require axiomasoft/chatom-poll
npm install @axiomasoft/chatom @axiomasoft/chatom-poll
```

Follow the [feature installation steps](/getting-started/installation#add-a-feature) to apply its schema.

A client plugin (`ChatomPlugin`, a list of renderers keyed by node slug) is installed with the app. In Vue, `createChatom` installs the chat together with the plugins and takes the place of `ChatomPlugin`:

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { poll } from "@axiomasoft/chatom-poll/vue";

createApp(App).use(createChatom({ chat, plugins: [poll()] })).mount("#app");
```

In React, pass the plugins to the provider: `<ChatomProvider chat={chat} plugins={[poll()]}>`, with `poll` imported from `@axiomasoft/chatom-poll/react`. A renderer registry is frozen when the app is created, so a second renderer for the same slug is refused unless it explicitly replaces the first. See [Polls](/packages/poll/) for the renderers a feature package ships.

## 5. The widget

For a page with no build step, load the bundled script and drop in the tag. Vue and the kits are bundled in, and the element renders in a shadow root, so page styles do not leak in or out.

```html
<script type="module" src="/vendor/chatom/chatom-widget.js"></script>

<chatom-widget
  base-url="https://app.test/api/v1/chatom"
  auth-token="…"
  actor-id="1"
  variant="popup"
  corner="bottom-right"
  theme="light"
></chatom-widget>
```

chatom publishes no assets. Copy `node_modules/@axiomasoft/chatom/dist/widget/chatom-widget.js` into your `public/` directory (here `public/vendor/chatom/`) as part of your build, or import `@axiomasoft/chatom/widget/chatom-widget.js` from a bundler. The element observes these attributes: `base-url`, `actor-id`, `auth-token`, `actor-header`, `space`, `tenant` (the host's tenant, when tenancy is on), `variant` (`popup` or `drawer`), `corner`, `side`, `title`, `launcher-label` and `theme` (`light` or `dark`).

Things a string cannot express — an injected `fetch`, a ready transport, an Echo instance, header factories, name and avatar resolvers — go through the JS API:

```ts
import { mount } from "@axiomasoft/chatom/widget";

mount("#chat", {
  baseUrl: "https://app.test/api/v1/chatom",
  authToken: token,
  actorId: "1",
  echo, // your laravel-echo instance
});
```

## Troubleshooting

| Symptom | Likely cause |
| --- | --- |
| Messages load but never arrive live | No `transport`, or `CHATOM_BROADCAST` is `null`, or the private channel is not authorized in `routes/channels.php`. |
| `401` on every call | The REST API found no actor. Check the `Authorization` header and the guard. |
| A message shows only its fallback text | The renderer for that node kind is not registered in the client. |
| Everything is unstyled | The stylesheet `@axiomasoft/chatom/vue/style.css` is not imported. |

## Where next

- [Retry and reconnect](/guides/retry-and-reconnect)
- [Realtime vs webhooks](/concepts/realtime-vs-webhooks)
- [TypeScript exports](/reference/ts-exports)

## Vue composer drafts and send preparation

`ChannelView` and `MessageInput` accept an optional `draftAdapter` and `beforeSend`.
Use one adapter instance per authorized session. The adapter implements
`load(channelId)`, `save(channelId, text, expectedRevision)`, and
`clear(channelId, expectedRevision)`. Revisions are opaque. An expected revision
of `null` means the draft is absent. Make compare-and-set atomic across windows
and return a conflict with the current draft when the revision differs. Reject
storage failures. Abort the adapter's `signal` on logout or access revocation
and have storage fence calls already in progress.

The composer saves text after 300 ms of inactivity and flushes on channel
change, close, and submit. Subscribe to `draft-state` for updates or use
`#draft-status="{ state, resolveConflict }"` to replace the default status and
conflict controls. The resolution choices are `use-current` and `keep-local`.
Custom composers can use `useComposerDraft(channelId, adapter)` for the text,
state, explicit flush, and conflict resolution. The `ChannelView` input and
typing slots retain their existing slot props.

An async `beforeSend({ channelId, input, snapshot, signal })` can record a send
attempt before Chatom creates an optimistic row or runs the request. The input
is a frozen copy of the complete outgoing body, including attachment descriptors
and the generated `client_message_id`. The snapshot records the saved text and
revision and can be `null` when storage is unavailable or there is no draft.
Reject the hook to leave the current input and staged files available. Pass
`signal` to any cancellable preparation work. Channel changes, composer
disposal, actor changes, and adapter revocation abort preparation. With either
prop enabled, unsaved text and the built-in attachment selection stay in memory
for the channel and authorized `ChatomChat` session. A hook-only composer shares
one session per client and actor. Reopen the channel to restore its selection,
including uploads that finished while it was closed. The renderer creates preview
URLs from the staged files when mounted and revokes them when those files leave
its view. The draft adapter receives text and revisions only.

When Chatom accepts the prepared input, the built-in renderer removes the files
captured for that submission. Files added while preparation was pending stay
in the composer. Two panels on the same client and channel share one
preparation at a time.

After dispatch, Chatom's failed-message row retries the original body and key.
The composer tracks confirmations for five minutes on the chat and session,
so closing the composer does not prevent an authorized ACK from clearing the
original revision. A newer edit keeps its revision and stays in the
composer. Use a fresh adapter for a new authorization context.
