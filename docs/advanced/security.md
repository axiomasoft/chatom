---
title: Security
description: Egress profiles, webhook secrets, upload authority, the authorization matrix, and the CI gates that hold them.
---

# Security

chatom keeps unsafe states out of configuration. Private webhook delivery, signing keys, uploads, and message documents each have one boundary. The supported versions and the reporting channel are in [SECURITY.md](https://github.com/axiomasoft/chatom/blob/main/SECURITY.md).

## Egress profiles

Webhook delivery is HTTPS on port 443. `WebhookEgress::inspect()` resolves the host twice and denies the call when the answers differ. Metadata addresses and names are denied before any profile is consulted, including a profile that allows every address. The same denial covers loopback, link-local, documentation, multicast, and the IPv4-translation prefixes.

The implicit profile `public` allows only public addresses. A named profile may add private CIDRs and an optional host list. An endpoint stores that profile's name. Only `trusted_global` scope with a finite allowlist may use a private profile, and only `chatom:webhooks:egress-profile` or `EndpointAudience::assignEgressProfile` may set it. The Gate ability is `chatom.webhooks.manage-egress`; an undefined ability denies the write and writes no audit row. Ordinary endpoint create and update cannot select a private profile.

Details and the operator command are in [Webhooks](/packages/webhooks/outbox-and-relay).

## Secret store

Signing keys are read and rotated through `Chatom\Webhooks\Contracts\WebhookSecretStore`. `Secret` reveals plaintext only from `reveal()`. Printing, JSON, debug output, and serialization do not. The delivery job carries delivery and space identifiers, not the key. A host may replace the store with its own; the package uses `bindIf` so an existing binding stays.

## Uploads and the media probe

Creating an attachment requires `SendMessage` on the channel. The voice-message probe runs `ffprobe` only after the path resolves inside the system temp directory or `upload_tmp_dir`. The process is started with `-protocol_whitelist file` and a `file:` URL, so the probe cannot fetch a remote target.

## Authorization matrix

`tests/Integration/Security/authorization-matrix.php` is the list of who may run each operation. Every row names all eight roles: `outsider`, `guest`, `member`, `muted`, `removed`, `moderator`, `owner`, `other_space`. Add a compiled operation or a new mutating route there, with the reason for the grant. The coverage test fails when a catalog operation or an `api` route has no row.

## CI gates

The `security` job is separate from lint and test. It runs `composer audit --locked` at the root, `bash scripts/audit-packages.sh` in every package, `pnpm audit --prod --audit-level high`, and gitleaks `v8.24.2` (`git --redact`) with [`.gitleaks.toml`](https://github.com/axiomasoft/chatom/blob/main/.gitleaks.toml). Path exceptions are the planted webhook canaries and package test fixtures. Separate line patterns allow JSON sha256 digests, the Composer scripts `test:api-manifest`, `test:api-classification` and `test:api-snapshot`, and public `GPG_KEYS=` fingerprints. Those patterns do not ignore `plans/`, `composer.json`, `src/`, `config/`, or `docs/`. A credential in those paths is still reported. Dependabot opens weekly minor and patch updates for Composer (root and each package), npm, and GitHub Actions.

CodeQL analyzes JavaScript/TypeScript and GitHub Actions in public repositories. Private repositories run it only when the repository variable `CHATOM_CODEQL_ENABLED` is `true`, after [GitHub Code Security is enabled](https://docs.github.com/en/code-security/reference/code-scanning/troubleshoot-analysis-errors/private-repository-enablement). Otherwise CodeQL is explicitly skipped; this is not a successful analysis. The CI aggregator still requires the job to be present and refuses a failure, cancellation, or a skip when analysis is required. PHPStan, dependency audits, workflow security checks, and every other CI gate retain their existing requirements. The release qualifier still requires successful CodeQL evidence; a private opt-out CI run is not a complete release qualification.

## Operator note

Run the webhook worker on a network that cannot reach instance metadata or other internal services, except the private CIDRs named in an egress profile. A profile is an exception for one destination, not a reason to place the worker inside the protected network.
