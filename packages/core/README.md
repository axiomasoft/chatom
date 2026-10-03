# @axiomasoft/chatom

Transport-agnostic PHP core and TypeScript clients for chatom. See [the plugin guide](../../docs/advanced/plugins.md)
for PHP registration and frontend renderer factories.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
app.use(createChatom({ chat, plugins: [] }));
```

React accepts the same factories through `<ChatomProvider chat={chat} plugins={plugins}>`.
