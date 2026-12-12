# Security policy

## Supported versions

Each package is versioned independently. For each package below, only the latest minor of its `1.x`
line receives security fixes; use the latest patch of that minor. Older minors and pre-1.0 builds
are unsupported. All packages start at `1.0.0`.

| Composer package | npm package | Supported line |
| --- | --- | --- |
| `axiomasoft/chatom` | `@axiomasoft/chatom` | Latest `1.x` minor |
| `axiomasoft/chatom-attachments` | `@axiomasoft/chatom-attachments` | Latest `1.x` minor |
| `axiomasoft/chatom-poll` | `@axiomasoft/chatom-poll` | Latest `1.x` minor |
| `axiomasoft/chatom-voice-message` | `@axiomasoft/chatom-voice-message` | Latest `1.x` minor |
| `axiomasoft/chatom-webhooks` | — | Latest `1.x` minor |
| `axiomasoft/chatom-forum` | `@axiomasoft/chatom-forum` | Latest `1.x` minor |
| `axiomasoft/chatom-testkit` (dev only) | `@axiomasoft/chatom-testkit` (dev only) | Latest `1.x` minor |

The [support matrix](docs/reference/compatibility.md) covers PHP 8.4–8.6 and Laravel 13.

## Reporting a vulnerability

Report unpublished vulnerabilities through [GitHub Security Advisories](https://github.com/axiomasoft/chatom/security/advisories/new). Do not open a public issue for an unpublished vulnerability. This channel is unchanged.

## What counts as a vulnerability

A vulnerability is a reachable bypass of a boundary chatom promises to enforce:

- authentication or authorization, including a missing grant on a compiled operation or HTTP route
- disclosure of a webhook signing secret outside `Secret::reveal()`
- webhook egress to an always-denied address, metadata name, or address outside the endpoint's egress profile
- an upload or media probe that escapes the temporary directory or runs without `SendMessage`
- a stored message document that exceeds a configured depth, node, byte, or plain-text limit

An operator who sets `messages.unsafe_unbounded` has turned those document limits off. That configuration is not a vulnerability. Test canaries and fixture keys under `tests/` are not credentials.

The protection model is described in [docs/advanced/security.md](docs/advanced/security.md).
