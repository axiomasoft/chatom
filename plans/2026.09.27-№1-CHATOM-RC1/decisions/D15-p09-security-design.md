---
id: D15
date: 2026-10-03
status: accepted
item: P09.1
items: [P09.1, P09.2, P09.3, P09.4, P09.5, P09.6]
supersedes: []
superseded_by: null
---

# D15 — P09 design: egress profiles, secret store, upload authority, matrix, fuzz and CI choices

**Actor:** claude-opus-5-5/high, `task:plan-design 2026.09.27-№1-CHATOM-RC1 P09`, 2026-10-03.
**Evidence:** code at HEAD `62987df5` (facts cited by path in each section).

## Facts that shaped the choices

- `packages/webhooks` exposes no public endpoint-management API: `EndpointAudience`, `WebhookEgress`,
  `DeliveryGate`, `WebhookEndpoint` are `Internal`; `resources/contracts/php-api.json` lists only
  `WebhooksPlugin`/`WebhooksServiceProvider`. `allow_private_network` (bool, V1 step) turns off the whole
  private/reserved check in `WebhookEgress::classify()` for a `trusted_global` endpoint with a finite scope
  allowlist (`DeliveryGate::egress()`, `DeliverWebhook` redirect loop line ~221).
- Signing secrets already use `encrypted` casts and `$hidden`; rotation keeps `previous_signing_secret`
  plus `previous_secret_expires_at` (`EndpointAudience::rotateSecret`). `rotateSecret` writes no audit record.
- `FfprobeAttachmentProbe` already uses argv `Process`, timeout, stdout byte caps and `-t` decode bound;
  it passes the raw upload path without a protocol guard and puts ffprobe stderr into the exception reason.
- `AttachmentService::upload()` authorizes with `ChannelPolicy::view()` only; finfo MIME, spoof check,
  type allowlist and size limit run before bytes are stored; finalize (`EloquentAttachmentStoreRepository`)
  already locks and checks actor, channel and `Validated` state.
- 30 operations exist (`tests/Integration/Pipelines/all.txt`); `channel.create`, `channel.open-direct`,
  `read.mark` have no `authorize` stage. Realtime channel authorization is host-owned
  (`docs/realtime/broadcasting.md` §headless).
- CI (`.github/workflows/ci.yml`) has no audit, secret scanning or dependency-update config; `SECURITY.md`
  has no supported-versions table; `docs/advanced/security.md` does not exist.

## Solution

### 1 Egress authority (P09.1).

Profiles are defined only in config
`chatom-webhooks.egress.profiles.<name> = {allowed_private_cidrs: list, allowed_hosts: list}`; the
implicit profile `public` (no private ranges) is the default and cannot be redefined. Endpoints store
`egress_profile` (nullable string, `null` = `public`) through a **new schema step**
(V1 steps stay immutable); the step drops `allow_private_network` and does not translate `true` rows
(fail-closed: such endpoints become public-only; documented in `UPGRADING.md`). `DeliveryScope`
no longer grants private egress; a non-public profile still requires `trusted_global` + finite allowlist.
Assignment goes only through `EndpointAudience::assignEgressProfile(endpoint, ?profile, ActorRef by)`,
which checks Laravel Gate ability `chatom.webhooks.manage-egress` (undefined ability ⇒ denied) and
records `AuditAction::Endpoint` with outcome `egress_profile_changed` (old/new profile names, actor).
Operator path: `php artisan chatom:webhooks:egress-profile {endpoint} {profile|--clear}` (shell authority,
audit actor `system:cli`). `create()/update()` lose the `allowPrivateNetwork`/`allow_private_network`
inputs (Internal API, no SemVer surface). No public endpoint-management API is introduced in P09.
### 2 Always-deny set (P09.1).

Evaluated before any profile allowance, for every resolved address,
literal and redirect hop: whole `169.254.0.0/16`, `fe80::/10`, `0.0.0.0/8`, `127.0.0.0/8`, `::1/128`,
`::/128`, multicast/reserved, plus explicit metadata addresses outside link-local:
`100.100.100.200/32` (Alibaba), `fd00:ec2::254/128` (AWS IMDS IPv6), `fd00:ec2::23/128`
(EKS Pod Identity IPv6), `fd20:ce::254/128` (GCP IPv6), `192.0.0.192/32` (Oracle), `168.63.129.16/32` (Azure WireServer).
Host deny: `metadata.google.internal`, `metadata.goog`, `metadata.tencentyun.com`, `instance-data`, `instance-data.ec2.internal`.
Basis: owner-requested Perplexity check `artifacts/P09-design-rag/pplx-01-metadata-and-gitleaks.md` (provenance, not authority);
the executor puts the vendor doc URL next to each constant. A profile CIDR overlapping the set is a config compile error
(`chatom:config` / boot), not a silent subtraction.
### 3 Secret store (P09.2).

`#[Spi(kind: IMPLEMENT)] Chatom\Webhooks\Contracts\WebhookSecretStore` with
`current(string $endpointId): Secret`, `previous(string $endpointId, DateTimeImmutable $at): ?Secret`,
`rotate(string $endpointId, #[\SensitiveParameter] Secret $next, DateTimeImmutable $graceUntil): int`
(returns the new version). `Chatom\Webhooks\Data\Secret` (final, readonly value + version): `reveal()`
is the only accessor; `__toString`/`jsonSerialize`/`__debugInfo` return `[redacted]`; `__serialize`
and `__unserialize` throw `LogicException`. Default binding: encrypted-column store over the existing
columns (no schema change). Delivery signs with `current()`; `rotateSecret` delegates to the store and
now writes an audit record (outcome `secret_rotated`, version only). Dual-signature header format stays P10.2.
### 4 Upload authority (P09.3).

Upload requires `ChannelAction::SendMessage` through `Authorizer::authorize()`
(muted members and guests without the grant are refused) in both `AttachmentService::upload()` and the
HTTP controller; storage key segments are validated against `^[A-Za-z0-9_-]{1,128}$` before composing;
`FlysystemStorageDriver::delete/temporaryUrl` refuse locators that do not resolve under `chatom/`.
Unsigned URLs remain allowed on disks that cannot sign; a doctor health check reports it (no new setting).
### 5 Probe guard (P09.3).

The probe validates the path itself (realpath, regular file, not a symlink, under
`sys_get_temp_dir()` or `ini_get('upload_tmp_dir')`), re-sniffs `audio/*` with finfo, enforces the
voice size cap before spawning, passes the input as `file:<realpath>` with `-protocol_whitelist file`
and `-nostdin`, and reports a bounded, path-free reason. It creates no temp files.
### 6 Matrix (P09.4).

One table `tests/Integration/Security/authorization-matrix.php` → generated Pest
dataset. Roles: `outsider`, `guest`, `member`, `muted`, `removed`, `moderator`, `owner`, `other_space`.
Entries: `php` (ChatManager/Operations), `http` (registered routes), `realtime` (the documented callback
contract `Authorizer::memberOf/can` used by host `routes/channels.php`), `job` (worker re-execution after
membership loss: `ReauthorizeScopedWork`, `RunAgentHandler`). A coverage test fails when an operation in
the compiled catalog or an `api` route has no matrix row. Unauthenticated entries are intentional
rows with a written reason (`channel.create`, `channel.open-direct`, `read.mark`).
### 7 Fuzz (P09.5).

No new dependency: a seeded in-repo generator (`tests/Support/Fuzz/`) with
`CHATOM_FUZZ_SEED` (default fixed) and `CHATOM_FUZZ_CASES` (default 300). `giorgiosironi/eris` is not adopted.
### 8 CI (P09.5).

New `security` job: `composer audit --locked` (root) and per package after install,
`pnpm audit --prod --audit-level high`, gitleaks CLI through the pinned container image
(`ghcr.io/gitleaks/gitleaks:v8.24.2`, `git --redact`; `detect` is deprecated; the action license applies only to
`gitleaks/gitleaks-action` — pplx-01) with `.gitleaks.toml` allowlisting
test canaries; Dependabot (composer root+packages, npm, github-actions; weekly, grouped). SAST is excluded
(PHPStan/Larastan already gate). `SECURITY.md` gets supported versions per `PLAN2.D18` and the pre-1.0 policy.

## Compatibility

Pre-1.0 and unpublished (P12 candidate 0.5.0, Packagist 404). New public surface: `WebhookSecretStore`,
`Secret`, the egress config section and the artisan command — added to the webhooks API manifest.
Behavior changes: `allow_private_network` removed (fail-closed), upload needs `SendMessage`. Both go to
`UPGRADING.md`. Dependency direction is unchanged (webhooks/attachments/voice-message → core public API).

## Why

The owner asked for unsafe states to be unreachable by configuration; the boolean escape hatch and
view-only upload are the two reachable ones in the current code. Keeping management internal avoids
inventing a public endpoint API inside a hardening phase while still giving the privileged path an
ability, an operator command and an audit trail.
