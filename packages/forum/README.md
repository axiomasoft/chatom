# @axiomasoft/chatom-forum

PHP companion plugin and Vue client for chatom.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { forum } from "@axiomasoft/chatom-forum/vue";
app.use(createChatom({ chat, plugins: [forum()] }));
```

Forum has no React adapter; its factory declares the plugin id without document nodes.

See [the plugin guide](../../docs/advanced/plugins.md) for registration and testing.
