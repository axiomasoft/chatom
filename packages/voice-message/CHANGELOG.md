# Changelog

## [1.0.0] - Unreleased

- Harden JSON decoding depth/error handling and codec name validation in `FfprobeMediaProbe`, cap rendered client waveform bars to 128 peaks, and reject control characters in playback URLs.

- Preserve the requested waveform resolution for short clips with enough samples. Ignore late playback failures from superseded requests in React and Vue.

- Preserve the timeout diagnostic even when the ffprobe executable path is long.

- Reject invalid or overflowing media durations and bound probe output and waveform memory. Restrict playback URLs to HTTP and HTTPS.

- Finish ffprobe/ffmpeg cleanup before returning from output-limit or timeout failures so a later garbage collection cannot repeat the failed output callback.

- Declare configuration and ffprobe health identities without constructing runtime handlers during graph compilation. Existing diagnostic codes and upload behavior are preserved.

- Версия пакета управляется независимо; Composer и npm используют одну версию, тег монорепозитория — `voice-message/vX.Y.Z`. Проверки совместимости используют предыдущий тег этого пакета.

- JavaScript now ships as `@axiomasoft/chatom-voice-message` with its own framework and CSS exports, build output and a peer dependency on `@axiomasoft/chatom ^1.0.0`. Replace `@axiomasoft/chatom/voice-message` imports with `@axiomasoft/chatom-voice-message`.

- Extracted from axiomasoft/chatom; voice messages now ship as `axiomasoft/chatom-voice-message` with required `ext-fileinfo` and `symfony/process`.
- The provider registers the plugin with `Plugins::add()`: installing the package registers it, and the host no longer lists it in the removed `modules` config key. Switch it off with `extra.laravel.dont-discover` or `chatom.plugins.disabled`; its tables stay and report as `unregistered`.
