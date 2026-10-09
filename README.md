# chatom

Embeddable, transport-agnostic Laravel chat **engine** — spaces, channels, members and messages. MIT, self-hosted, headless.

Current Composer names: `axiomasoft/chatom` (engine), `axiomasoft/chatom-full` (engine + delivery + attachments + presence). Forum/poll/voice-message stay `axiomasoft/chatom-forum`, `axiomasoft/chatom-poll`, `axiomasoft/chatom-voice-message`. `axiomasoft/chatom-core` is not an install name.

Path-repository clones and npm workspaces are not release proof. Packed consumers: P11.2 Laravel comments, P11.3 `@axiomasoft/chatom` + `@axiomasoft/chatom-forum` tarballs. See [Release truth](docs/reference/release-truth.md).

## Documentation

VitePress sources live in [`docs/`](docs/). Start at [introduction](docs/getting-started/introduction.md), then [installation](docs/getting-started/installation.md) and the [glossary](docs/concepts/glossary.md).

Generated public exports: [PHP](docs/reference/php-exports.md), [TypeScript](docs/reference/ts-exports.md).

Operator cookbooks: [diagnosis](docs/operations/diagnosis.md), [recovery](docs/operations/recovery.md), [retry/reconnect](docs/guides/retry-and-reconnect.md), [privacy](docs/guides/privacy.md).

### Run the docs locally

```bash
cd docs
npm install
npm run docs:dev
```

## Performance

[Measured performance](docs/reference/performance.md) publishes host-labelled historical evidence, methodology and local reproduction. Numbers are observations, not guarantees. PR smoke compares paired runs on one host; nightly records the full catalog and natural-choice query plans. Machine configurations and accepted local baselines stay outside Git.

## Governance

[LICENSE](LICENSE) (MIT) · [SECURITY](SECURITY.md) · [CONTRIBUTING](CONTRIBUTING.md) · [SUPPORT](SUPPORT.md) · [UPGRADING](UPGRADING.md) · [CODE OF CONDUCT](CODE_OF_CONDUCT.md)

This repository is not published to Packagist/npm by this documentation set. Tags and release notes are a later release step.
