# axiomasoft/chatom-attachments

Attachment upload and storage for chatom, with Vue and React renderers for image nodes.

## Installation

```bash
composer require axiomasoft/chatom-attachments
npm install @axiomasoft/chatom-attachments @axiomasoft/chatom
```

## Usage

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { attachments } from "@axiomasoft/chatom-attachments/vue";
app.use(createChatom({ chat, plugins: [attachments()] }));
```

For React, import `attachments` from `@axiomasoft/chatom-attachments/react`. Import the framework-specific `style.css` subpath once in your app.

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/packages/attachments/index.md

## Changelog

See the repository [CHANGELOG.md](../../../../CHANGELOG.md).

## License

MIT
