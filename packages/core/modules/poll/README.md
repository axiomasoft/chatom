# Poll module (axiomasoft/chatom)

Interactive polls for chatom: server-authoritative voting with live tallies and Vue and React renderers.

## Installation

```bash
composer require axiomasoft/chatom
npm install @axiomasoft/chatom-poll
```

## Usage

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { poll } from "@axiomasoft/chatom-poll/vue";
app.use(createChatom({ chat, plugins: [poll()] }));
```

For React, import `poll` from `@axiomasoft/chatom-poll/react`. Import the framework-specific `style.css` subpath once in your app.

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/packages/poll/index.md

## Changelog

See the repository [CHANGELOG.md](../../../../CHANGELOG.md).

## License

MIT
