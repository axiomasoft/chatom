# Security policy

## Supported versions

chatom is pre-1.0. Only the latest minor of the current pre-1.0 line receives security fixes. Older pre-1.0 minors do not.

| Version | Security fixes |
| --- | --- |
| Latest pre-1.0 minor (current release `1.0.0-rc.1`) | Yes |
| Older pre-1.0 minors | No |

Supported runtimes, from the support matrix: PHP 8.4 and 8.5, Laravel 12 and 13.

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
