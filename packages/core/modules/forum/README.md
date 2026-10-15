# Forum module

Q&A forum for chatom: topics, answers, votes, accepted answers, moderation and ranking on the channel-type framework.

## Installation

The PHP side ships inside `axiomasoft/chatom`: list `chatom.forum` in `chatom.modules`.

```bash
npm install @axiomasoft/chatom-forum
```

## Usage

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { forum } from "@axiomasoft/chatom-forum/vue";
app.use(createChatom({ chat, plugins: [forum()] }));
```

Forum has no React adapter; its factory declares the plugin id without document nodes.

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/packages/forum/index.md

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT
