# @axiomasoft/chatom-poll

PHP companion plugin and Vue/React document renderers for chatom.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { poll } from "@axiomasoft/chatom-poll/vue";
app.use(createChatom({ chat, plugins: [poll()] }));
```

For React, import `poll` from `@axiomasoft/chatom-poll/react` and pass `poll()` to `ChatomProvider.plugins`.
Import the framework-specific `style.css` subpath once in your app.

See [the plugin guide](../../docs/advanced/plugins.md) for registration and testing.
