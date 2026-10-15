# Voice-message module (axiomasoft/chatom)

Voice messages for chatom: a voice_message node over an audio attachment with a measured duration and waveform.

## Installation

```bash
composer require axiomasoft/chatom
npm install @axiomasoft/chatom-voice-message
```

## Usage

```ts
import { createChatom } from "@axiomasoft/chatom/vue";
import { voiceMessage } from "@axiomasoft/chatom-voice-message/vue";
app.use(createChatom({ chat, plugins: [voiceMessage()] }));
```

For React, import `voiceMessage` from `@axiomasoft/chatom-voice-message/react`. Import the framework-specific `style.css` subpath once in your app.

## Documentation

https://github.com/axiomasoft/chatom/blob/main/docs/packages/voice-message/index.md

## Changelog

See the repository [CHANGELOG.md](../../../../CHANGELOG.md).

## License

MIT
