# axiomasoft/chatom

Transport-agnostic Laravel chat domain core: spaces, channels, members, messages, reactions, pins and mentions, with TypeScript clients.

## Installation

```bash
composer require axiomasoft/chatom
npm install @axiomasoft/chatom
```

## Usage

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
app.use(createChatom({ chat, plugins: [] }));
```

React accepts the same factories through `<ChatomProvider chat={chat} plugins={plugins}>`. For PHP registration and frontend renderer factories see the [plugin guide](https://github.com/axiomasoft/chatom/blob/main/docs/advanced/plugins.md).

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/getting-started/introduction.md

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT
