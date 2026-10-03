# @axiomasoft/chatom-voice-message

PHP companion plugin and Vue/React document renderers for chatom.

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { voiceMessage } from "@axiomasoft/chatom-voice-message/vue";
app.use(createChatom({ chat, plugins: [voiceMessage()] }));
```

For React, import `voiceMessage` from `@axiomasoft/chatom-voice-message/react` and pass `voiceMessage()` to `ChatomProvider.plugins`.
Import the framework-specific `style.css` subpath once in your app.

See [the plugin guide](../../docs/advanced/plugins.md) for registration and testing.
