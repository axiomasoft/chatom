# Security policy

## Supported versions

Only the latest minor of the current line receives security fixes. Older minors and the pre-1.0 builds do not.

| Version | Security fixes |
| --- | --- |
| Latest `1.x` minor (current release `1.0.0`) | Yes |
| Older minors and pre-1.0 builds | No |

Supported runtimes, from the support matrix: PHP 8.4 and 8.5, Laravel 13.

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
