# @axiomasoft/chatom-attachments

PHP companion plugin and Vue/React document renderers for chatom.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { attachments } from "@axiomasoft/chatom-attachments/vue";
app.use(createChatom({ chat, plugins: [attachments()] }));
```

For React, import `attachments` from `@axiomasoft/chatom-attachments/react` and pass `attachments()` to `ChatomProvider.plugins`.
Import the framework-specific `style.css` subpath once in your app.

See [the plugin guide](../../docs/advanced/plugins.md) for registration and testing.
