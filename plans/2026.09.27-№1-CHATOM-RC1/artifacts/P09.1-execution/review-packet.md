Perform the owner-requested independent read-only security review of Chatom plan item P09.1 using Grok 4.7/high. Deliver a concrete review, not a plan. Never modify files, git state, product journal, or plan carriers. Do not spawn agents. Use only read-only tools and read-only shell inspection; do not run broad suites. Review current implementation against plans/2026.09.27-№1-CHATOM-RC1/phases/P09/P09.1.md and decisions/D15-p09-security-design.md. This is a separate reviewer session authorized by the owner under D17. Other dirty work belongs to the owner and is outside this review.

Read artifacts/P09.1-execution/review-files.txt under that plan directory for exact product scope and inspect its git diff plus untracked new files. Key risks: SSRF literals and DNS, mapped/compatible IPv6, CIDR overlap at compilation, always-denied vendor endpoints and hostnames, redirect hops and pinning, profile authority requiring Gate or operator, revision/audit and rollback, multi-space storage, V1 immutability, fail-closed V2 migration up/down, config/docs/API manifest accuracy. Current SQLite package suite: 150 passed, 2 PostgreSQL-only skipped; unit/management tests cover metadata under an adversarial profile and unknown profile suppression. PHP84/PostgreSQL checks are currently running and their logs are in artifacts/P09.1-execution/checks. Missing unfinished evidence is not a product bug. A scoped core audit-recorder allowlist addition is intentional to retain from/to, including null.

Return concise JSON or prose with verdict GREEN / ATTENTION / RED. For every actionable finding give severity, exact file and line, concrete trigger and impact, and smallest fix. Distinguish demonstrated defects from optional improvements; do not invent risks. If none, state no actionable findings and describe review coverage and limits. Do not attempt repairs or closure.


All necessary scope contents are provided below. Deliver the review from this packet in your final response. No tools or external actions are needed.

## P09.1 requirements
### P09.1 — Egress profiles, metadata deny-list, privileged ability + audit

**Intent:** Булев `allow_private_network` исчезает: приватный egress возможен только через именованный config-профиль
(`allowed_private_cidrs`/`allowed_hosts`), назначаемый endpoint привилегированным путём (Gate ability
`chatom.webhooks.manage-egress` или операторская команда) с audit-записью; cloud metadata и link-local запрещены всегда,
на каждой доставке и каждом redirect hop; doctor проверяет DNS-резолюцию хостов профилей.

**Why:** аудит 2026-09-25 §«Private-network escape hatch» (`audits/2026-09-25-audit.md`); D15 §1–2. Сейчас `allow_private_network=true`
при `trusted_global` отключает всю проверку приватных/зарезервированных адресов в `WebhookEgress::classify()`, включая
169.254.169.254. Implementation/xhigh: SSRF security boundary + schema step.

**Scope Included:**
- Config `chatom-webhooks.egress.profiles` (секция в `WebhooksSection`/`WebhookDeliveryPolicy` или новый `EgressProfiles` settings):
  `<name> => ['allowed_private_cidrs' => list<string>, 'allowed_hosts' => list<string>]`; имя `^[a-z0-9][a-z0-9_-]{0,63}$`; `public` зарезервировано.
  Компиляция конфигурации отклоняет: невалидный CIDR, CIDR, пересекающий always-deny набор, wildcard host, переопределение `public`.
- `WebhookEgress::inspect(string $url, EgressProfile $profile)` вместо `bool $allowPrivate`: порядок — parse → always-deny (адрес и host)
  → публичный адрес разрешён → приватный адрес разрешён только если входит в CIDR профиля **и** host входит в `allowed_hosts`, если список непуст.
  Always-deny набор — D15 §2 (константы с URL вендорской документации в комментарии). IPv4-mapped/compat IPv6 нормализуются до проверки.
- Schema step (новый файл в `packages/webhooks/src/Internal/Schema/Steps/V2/`, регистрация в `WebhooksSchemaComponent::steps()`
  и default-space migration в `packages/webhooks/database/migrations/`): add `egress_profile` nullable string(64), drop `allow_private_network`;
  `down()` обратим (bool default false, без восстановления данных). Обновить golden schema и `docs/reference/data-model.md` генераторами.
- `WebhookEndpoint`: `egress_profile` в fillable/casts/phpdoc; убрать `allow_private_network`.
- `DeliveryGate::egress()` и redirect-цикл `DeliverWebhook` используют профиль endpoint; неизвестный в конфиге профиль → delivery
  suppressed с новым `SuppressionReason::EgressProfileUnknown`; не-`public` профиль без `trusted_global` + finite allowlist → suppressed.
- `EndpointAudience`: удалить параметр `allowPrivateNetwork` и ключ `allow_private_network` из `create/update`; добавить
  `assignEgressProfile(WebhookEndpoint $endpoint, ?string $profile, ActorRef $by, bool $operator = false): WebhookEndpoint` —
  без `$operator` проверяет `Gate::allows('chatom.webhooks.manage-egress', [$endpoint, $profile])`, иначе `AuthorizationException`;
  bump `revision`; audit `AuditAction::Endpoint`, outcome `egress_profile_changed`, target `{endpoint_id, from, to}`, actor `$by`.
- Команда `chatom:webhooks:egress-profile {endpoint} {profile?} {--clear} {--space=default}` (регистрация через `WebhooksPlugin`),
  actor `ActorRef::of('system', 'cli')`, `$operator = true`; неизвестный профиль → exit 1 без записи.
- Health check `EgressProfileDoctorSlice` (`->healthCheck()` в `WebhooksPlugin`): для каждого `allowed_hosts` — резолюция через `DnsResolver`;
  адрес вне CIDR профиля или в always-deny → fail; без профилей → ok.
- Docs: `docs/realtime/webhooks.md` раздел «Private egress profiles»; `UPGRADING.md` — удаление флага (fail-closed), назначение профиля командой.

**Scope Excluded:** публичный endpoint-management API; отдельный egress worker/network policy; UI warning (headless); fuzz (P09.5); секреты (P09.2).

**Inputs:** `decisions/D15-p09-security-design.md` (§1, §2) · `artifacts/P09-design-rag/pplx-01-metadata-and-gitleaks.md` · `audits/2026-09-25-audit.md` (§Безопасность) · `phases/P09/P09.md` ·
`phases/P08/P08.closed.md`

**Files:** `packages/webhooks/src/Internal/Services/{WebhookEgress,EgressDecision,DeliveryGate,EndpointAudience}.php`; `packages/webhooks/src/Internal/Jobs/DeliverWebhook.php`;
`packages/webhooks/src/Internal/{Settings,Sections}/**`; `packages/webhooks/src/Internal/Schema/**`; `packages/webhooks/database/migrations/**`;
`packages/webhooks/src/Internal/Console/EgressProfileCommand.php`; `packages/webhooks/src/Internal/Services/EgressProfileDoctorSlice.php`;
`packages/webhooks/src/Enums/Internal/SuppressionReason.php`; `packages/webhooks/src/Models/Internal/WebhookEndpoint.php`; `packages/webhooks/src/WebhooksPlugin.php`;
`packages/webhooks/config/chatom-webhooks.php`; `packages/webhooks/resources/contracts/php-api.json`; `packages/webhooks/tests/**`;
`tests/Golden/schema/*.json`; `docs/reference/{data-model,config-schema,commands}.md`; `docs/realtime/webhooks.md`; `UPGRADING.md`.

**Required Reads:** 1) `decisions/D15-p09-security-design.md`; 2) `packages/webhooks/src/Internal/Services/WebhookEgress.php`;
3) `packages/webhooks/src/Internal/Services/EndpointAudience.php`; 4) `packages/webhooks/src/Internal/Services/DeliveryGate.php`;
5) `packages/webhooks/src/Internal/Jobs/DeliverWebhook.php` (redirect loop); 6) `packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php`;
7) `packages/webhooks/src/Internal/Schema/WebhooksSchemaComponent.php`; 8) `decisions/D12-p08-8-external-schema-sync.md`

**Implementation Rules:**
- V1 schema steps не меняются; новый step — отдельный файл, зарегистрированный после V1.
- Нет пути, где endpoint API/параметр метода включает приватный egress без профиля из конфига.
- Always-deny применяется к literal-адресам, DNS-ответам, повторной резолюции и каждому redirect hop.
- Gate-проверка и audit — внутри одной операции назначения; отказ Gate не пишет ни endpoint, ни audit.
- Сообщения исключений/suppression reason не содержат URL с userinfo, query или резолвленные адреса.

**Code Guidance:** CIDR-сравнение — существующий `samePrefix()` обобщить на IPv6 (16 байт); профиль — readonly VO
`EgressProfile{name, cidrs, hosts}`, `EgressProfile::public()`; DNS — только через `DnsResolver` (тесты подменяют резолвер, как
`WebhookEndpointSecurityTest`).

**Validation:**
- `(cd packages/webhooks && COMPOSER_ROOT_VERSION=1.0.0-rc.1 composer install -q && composer test)` → passed, включая новые тесты:
  профиль `corp` с `10.20.0.0/16` разрешает `10.20.1.5` и отклоняет `10.21.0.1`; `169.254.169.254`, `fd00:ec2::254`, `100.100.100.200`,
  `168.63.129.16`, `fd20:ce::254`, `::ffff:169.254.169.254`, `metadata.google.internal` и `metadata.tencentyun.com` отклоняются в профиле, чей CIDR их покрывает (конфиг с таким CIDR —
  ошибка компиляции); redirect с публичного на metadata → suppressed; неизвестный профиль → `egress_profile_unknown`;
  `assignEgressProfile` без ability → `AuthorizationException`, endpoint и audit не изменены; с ability → revision+1 и одна audit-запись
  `egress_profile_changed`; команда `--clear` → `null` + audit actor `system:cli`; doctor slice fail при host вне CIDR.
- Негативный контроль: временно удалить always-deny проверку → metadata-тесты краснеют (записать в Completion Notes).
- `PHP84 composer check` → exit 0; `PHP84 composer test` → passed; `PHP84 composer test:api-manifest` → passed.
- `grep -rn "allow_private_network\|allowPrivateNetwork" packages/webhooks/src packages/webhooks/tests` → только новый drop step.

**Deliverables:** профильный egress, always-deny набор, schema step, `assignEgressProfile` + команда + audit, doctor slice, docs и UPGRADING.
## D15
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

## packages/core/src/Audit/Internal/DatabaseAuditRecorder.php
<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Telemetry\Internal\Services\Redactor;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * Durable A24 trail on the application connection. Target keys are allow-listed;
 * bodies, secrets, and viewer projections never persist.
 */
final readonly class DatabaseAuditRecorder implements AuditRecorder
{
    /**
     * @var list<string>
     */
    private const array TARGET_KEYS = [
        'channel_id',
        'message_id',
        'member_id',
        'endpoint_id',
        'topic_id',
        'post_id',
        'role',
        'previous_role',
        'action',
        'reason_code',
        'projection',
        'space',
        'range_digest',
        'checkpoint',
        'event_id',
        'destination_revision',
        'count',
        'from',
        'to',
    ];

    public function __construct(
        private ConnectionInterface $connection,
        private string $table = 'chatom_audit_records',
    ) {}

    public function record(AuditRecord $record): void
    {
        $this->connection->table($this->table)->insert([
            'id' => $record->id ?? (string) Str::uuid(),
            'action' => $record->action->value,
            'actor_type' => $record->actor->type,
            'actor_id' => $record->actor->id,
            'target' => json_encode(self::target($record->target), JSON_THROW_ON_ERROR),
            'outcome' => $record->outcome,
            'correlation_id' => $record->correlationId,
            'occurred_at' => $record->occurredAt->format('Y-m-d H:i:s'),
        ]);
    }

    public function recorded(): array
    {
        return $this->connection->table($this->table)
            ->orderBy('occurred_at')
            ->get()
            ->map(fn (object $row): AuditRecord => new AuditRecord(
                action: AuditAction::from((string) $row->action),
                actor: ActorRef::of((string) $row->actor_type, (string) $row->actor_id),
                target: is_string($row->target)
                    ? (array) json_decode($row->target, true, 512, JSON_THROW_ON_ERROR)
                    : (array) $row->target,
                outcome: (string) $row->outcome,
                occurredAt: new DateTimeImmutable((string) $row->occurred_at),
                correlationId: $row->correlation_id !== null ? (string) $row->correlation_id : null,
                id: (string) $row->id,
            ))
            ->all();
    }

    /**
     * @param  array<string, mixed>  $target
     * @return array<string, string|null>
     */
    public static function target(array $target): array
    {
        $clean = [];

        foreach ($target as $key => $value) {
            if (! in_array($key, self::TARGET_KEYS, true)) {
                continue;
            }

            if ($value === null && in_array($key, ['from', 'to'], true)) {
                $clean[$key] = null;

                continue;
            }

            if (! is_scalar($value) || $value === '') {
                continue;
            }

            $clean[$key] = (string) $value;
        }

        /** @var array<string, mixed> $redacted */
        $redacted = Redactor::fields($clean);

        $out = [];

        foreach ($redacted as $key => $value) {
            if ((is_string($value) && $value !== '[redacted]') || ($value === null && in_array($key, ['from', 'to'], true))) {
                $out[(string) $key] = $value;
            }
        }

        return $out;
    }
}

## packages/webhooks/config/chatom-webhooks.php
<?php

declare(strict_types=1);

return [
    'enabled' => true,
    'egress' => [
        'profiles' => [],
    ],
    // Replace only the models you extend; unlisted entities keep the built-in models.
    'models' => [],
    'timeout' => env('CHATOM_WEBHOOK_TIMEOUT', 10),
    'lease_seconds' => env('CHATOM_WEBHOOK_LEASE_SECONDS', 40),
    'max_attempts' => env('CHATOM_WEBHOOK_MAX_ATTEMPTS', 5),
    'backoff' => [10, 30, 60, 300],
    'disable_after_failures' => env('CHATOM_WEBHOOK_DISABLE_AFTER', 10),
    'retention_days' => env('CHATOM_WEBHOOK_RETENTION_DAYS', 30),
    'replay_window_seconds' => env('CHATOM_WEBHOOK_REPLAY_WINDOW', 300),
    'rotation_window_seconds' => env('CHATOM_WEBHOOK_ROTATION_WINDOW', 86400),
    'max_redirects' => env('CHATOM_WEBHOOK_MAX_REDIRECTS', 3),
    'max_body_bytes' => env('CHATOM_WEBHOOK_MAX_BODY_BYTES', 262144),
];

## packages/webhooks/src/Enums/Internal/SuppressionReason.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums\Internal;

/**
 * Bounded reasons stored on a suppressed delivery. These are metric labels:
 * never an exception message, URL, or secret.
 */
enum SuppressionReason: string
{
    case EndpointDisabled = 'endpoint_disabled';
    case EndpointRevoked = 'endpoint_revoked';
    case DestinationRevised = 'destination_revised';
    case EventUnsubscribed = 'event_unsubscribed';
    case ScopeDenied = 'scope_denied';
    case SchemeDenied = 'scheme_denied';
    case UserinfoDenied = 'userinfo_denied';
    case UrlAmbiguous = 'url_ambiguous';
    case PortDenied = 'port_denied';
    case DnsFailed = 'dns_failed';
    case EgressProfileUnknown = 'egress_profile_unknown';
    case AddressDenied = 'address_denied';
    case RebindingDenied = 'rebinding_denied';
    case RedirectDenied = 'redirect_denied';
    case RedirectLimit = 'redirect_limit';
    case PayloadTooLarge = 'payload_too_large';
}

## packages/webhooks/src/Internal/Console/EgressProfileCommand.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Console;

use Chatom\Actors\Data\ActorRef;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Illuminate\Console\Command;
use InvalidArgumentException;

/** Operator authority, with the same revision and audit operation as the Gate path. */
final class EgressProfileCommand extends Command
{
    protected $signature = 'chatom:webhooks:egress-profile
        {endpoint : Endpoint identifier in the selected space}
        {profile? : Configured profile name, or public}
        {--clear : Restore the implicit public profile}
        {--space=default : Space owning the endpoint ledger}';

    protected $description = 'Assign or clear an audited webhook egress profile';

    public function handle(EndpointAudience $audience, EgressProfiles $policy, SpaceDefinitions $spaces): int
    {
        $name = $this->argument('profile');

        if (($this->option('clear') && $name !== null) || (! $this->option('clear') && $name === null)) {
            $this->error('Specify one profile or --clear.');

            return self::FAILURE;
        }

        $profile = $this->option('clear') ? null : (string) $name;

        if ($policy->profile($profile) === null) {
            $this->error('egress_profile_unknown');

            return self::FAILURE;
        }

        $space = $spaces->get(SpaceId::from((string) $this->option('space')));
        $endpoint = WebhookStorage::endpoint($space)->newQuery()->find($this->argument('endpoint'));

        if ($endpoint === null) {
            $this->error('endpoint_not_found');

            return self::FAILURE;
        }

        try {
            $audience->assignEgressProfile($endpoint, $profile, ActorRef::of('system', 'cli'), operator: true);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('egress_profile_changed');

        return self::SUCCESS;
    }
}

## packages/webhooks/src/Internal/Jobs/DeliverWebhook.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Jobs;

use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EgressDecision;
use Chatom\Webhooks\Internal\Services\PayloadAudience;
use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookSignature;
use Chatom\Webhooks\Internal\Services\WebhookStorage;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Delivers one WebhookDelivery after a current-policy recheck. Policy refusal
 * is suppressed. Transport failure stays retryable. The relay owns retries.
 */
final class DeliverWebhook implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        private readonly string $deliveryId,
        private readonly string $spaceId = 'default',
    ) {}

    public function handle(WebhookDispatcher $dispatcher): void
    {
        unset($dispatcher);

        $delivery = $this->resolveDelivery();

        if (! $delivery instanceof WebhookDelivery || $this->isTerminal(delivery: $delivery)) {
            return;
        }

        $endpoint = WebhookStorage::endpoint(app(SpaceDefinitions::class)->get(SpaceId::from($this->spaceId)))
            ->newQuery()->find($delivery->endpoint_id);

        if (! $endpoint instanceof WebhookEndpoint) {
            return;
        }

        $attempts = app(WebhookDeliveryAttempt::class);
        $token = $attempts->claim(delivery: $delivery);

        if ($token === null) {
            return;
        }

        $gate = app(DeliveryGate::class);
        $denial = $gate->denial(delivery: $delivery, endpoint: $endpoint);

        if ($denial !== null) {
            $attempts->suppress(delivery: $delivery, token: $token, reason: $denial);

            return;
        }

        $body = $this->body(delivery: $delivery, endpoint: $endpoint);

        if (strlen($body) > app(WebhookDeliveryPolicy::class)->maxBodyBytes) {
            $attempts->suppress(delivery: $delivery, token: $token, reason: 'payload_too_large');

            return;
        }

        $decision = $gate->egress(endpoint: $endpoint);

        if (! $decision->allowed || $decision->url === null) {
            $attempts->suppress(
                delivery: $delivery,
                token: $token,
                reason: $decision->reason ?? 'address_denied',
            );

            return;
        }

        try {
            $response = $this->send(delivery: $delivery, endpoint: $endpoint, body: $body, decision: $decision);
        } catch (Throwable $exception) {
            $recorded = $attempts->ackFailure(
                delivery: $delivery,
                token: $token,
                failureClass: 'transport',
                error: $exception->getMessage(),
            );

            if ($recorded) {
                $this->penalizeIfDead(delivery: $delivery, endpoint: $endpoint);
            }

            return;
        }

        if ($response instanceof EgressDecision) {
            $attempts->suppress(
                delivery: $delivery,
                token: $token,
                reason: $response->reason ?? 'redirect_denied',
            );

            return;
        }

        if ($response->successful()) {
            $recorded = $attempts->ackSuccess(delivery: $delivery, token: $token);

            if ($recorded) {
                $endpoint->forceFill([
                    'last_triggered_at' => now(),
                    'failure_count' => 0,
                ])->save();
            }

            return;
        }

        $recorded = $attempts->ackFailure(
            delivery: $delivery,
            token: $token,
            failureClass: 'http',
            error: "HTTP {$response->status()}",
        );

        if ($recorded) {
            $this->penalizeIfDead(delivery: $delivery, endpoint: $endpoint);
        }
    }

    private function body(WebhookDelivery $delivery, WebhookEndpoint $endpoint): string
    {
        $payload = $delivery->payload;
        $resourceRevision = isset($payload['__resource_revision']) ? (int) $payload['__resource_revision'] : null;
        $channelPosition = isset($payload['__channel_position']) ? (int) $payload['__channel_position'] : null;
        unset($payload['__resource_revision'], $payload['__channel_position']);
        $projected = app(PayloadAudience::class)->project(
            payload: $payload,
            allowlist: is_array($endpoint->data_allowlist) ? $endpoint->data_allowlist : null,
        );
        $family = app(EventFamilyRegistry::class)->findWire($delivery->event);

        if ($family === null || ! $family->webhook) {
            return (string) json_encode(EventEnvelope::sharedData($projected), JSON_THROW_ON_ERROR);
        }

        $actor = $projected['actor_id'] ?? $projected['sender_id'] ?? null;

        return (string) json_encode(EventEnvelope::wrap(
            wireKey: $delivery->event,
            eventId: (string) ($delivery->event_id ?? ''),
            data: $projected,
            space: $this->spaceId,
            actorId: is_string($actor) || is_int($actor) ? (string) $actor : null,
            resourceRevision: $resourceRevision,
            channelPosition: $channelPosition,
        ), JSON_THROW_ON_ERROR);
    }

    private function send(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        string $body,
        EgressDecision $decision,
    ): Response|EgressDecision {
        $url = (string) $decision->url;
        $host = (string) $decision->host;
        $port = (int) $decision->port;
        $pin = (string) $decision->pin;
        $redirects = 0;
        $limit = app(WebhookDeliveryPolicy::class)->maxRedirects;
        $gate = app(DeliveryGate::class);

        while (true) {
            $response = $this->post(
                delivery: $delivery,
                endpoint: $endpoint,
                body: $body,
                url: $url,
                host: $host,
                port: $port,
                pin: $pin,
            );

            if (! $this->isRedirect($response)) {
                return $response;
            }

            $redirects++;

            if ($redirects > $limit) {
                return EgressDecision::deny('redirect_limit');
            }

            $location = $response->header('Location');

            if ($location === '') {
                return EgressDecision::deny('redirect_denied');
            }

            $next = $this->absoluteUrl(current: $url, location: $location);
            $hop = $gate->egress(endpoint: $endpoint, url: $next);

            if (! $hop->allowed || $hop->url === null) {
                return EgressDecision::deny($hop->reason ?? 'redirect_denied');
            }

            $url = $hop->url;
            $host = (string) $hop->host;
            $port = (int) $hop->port;
            $pin = (string) $hop->pin;
        }
    }

    private function post(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        string $body,
        string $url,
        string $host,
        int $port,
        string $pin,
    ): Response {
        $timestamp = (string) now()->getTimestamp();
        $keyVersion = (string) ($endpoint->secret_version ?? 1);
        $eventId = (string) ($delivery->event_id ?? '');
        $destination = (string) ($delivery->destination_revision ?? ($endpoint->getKey().':'.$endpoint->revision));
        $signature = app(WebhookSignature::class)->sign(
            secret: (string) $endpoint->signing_secret,
            keyVersion: $keyVersion,
            timestamp: $timestamp,
            deliveryId: (string) $delivery->getKey(),
            eventId: $eventId,
            destinationRevision: $destination,
            body: $body,
        );

        return Http::timeout(app(WebhookDeliveryPolicy::class)->timeout)
            ->withOptions([
                'allow_redirects' => false,
                'curl' => [
                    CURLOPT_RESOLVE => [
                        (str_contains($host, ':') ? '['.$host.']' : $host).':'.$port.':'
                            .(str_contains($pin, ':') ? '['.$pin.']' : $pin),
                    ],
                ],
            ])
            ->withHeaders([
                'Content-Type' => 'application/json',
                'X-Chatom-Event' => $delivery->event,
                'X-Chatom-Signature' => $signature,
                'X-Chatom-Timestamp' => $timestamp,
                'X-Chatom-Delivery-Id' => (string) $delivery->getKey(),
                'X-Chatom-Event-Id' => $eventId,
                'X-Chatom-Key-Version' => $keyVersion,
                'X-Chatom-Destination' => $destination,
            ])
            ->withBody($body, 'application/json')
            ->post($url);
    }

    private function isRedirect(Response $response): bool
    {
        return in_array($response->status(), [301, 302, 303, 307, 308], true);
    }

    private function absoluteUrl(string $current, string $location): string
    {
        if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
            return $location;
        }

        $parts = parse_url($current);
        $origin = 'https://'.($parts['host'] ?? '');

        if (isset($parts['port'])) {
            $origin .= ':'.$parts['port'];
        }

        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        return $origin.'/'.$location;
    }

    private function penalizeIfDead(WebhookDelivery $delivery, WebhookEndpoint $endpoint): void
    {
        $delivery->refresh();

        if ($delivery->status === 'dead') {
            $this->penalizeEndpoint(endpoint: $endpoint);
        }
    }

    private function penalizeEndpoint(WebhookEndpoint $endpoint): void
    {
        $failures = $endpoint->failure_count + 1;

        $endpoint->forceFill([
            'failure_count' => $failures,
            'is_active' => $failures < app(WebhookDeliveryPolicy::class)->disableAfterFailures,
        ])->save();
    }

    private function isTerminal(WebhookDelivery $delivery): bool
    {
        return in_array($delivery->status, ['delivered', 'dead', 'suppressed'], true);
    }

    private function resolveDelivery(): ?WebhookDelivery
    {
        return WebhookStorage::delivery(app(SpaceDefinitions::class)->get(SpaceId::from($this->spaceId)))
            ->newQuery()->find($this->deliveryId);
    }
}

## packages/webhooks/src/Internal/Schema/Steps/V2/ReplacePrivateNetworkFlag.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema\Steps\V2;

use Chatom\Schema\Contracts\SchemaStep;
use Chatom\Schema\SpaceSchema;
use Illuminate\Database\Schema\Blueprint;

/** Fail closed: old private grants are discarded, never translated to profiles. */
final class ReplacePrivateNetworkFlag implements SchemaStep
{
    public function up(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table): void {
            $table->string('egress_profile', 64)->nullable();
            $table->dropColumn('allow_private_network');
        });
    }

    public function down(SpaceSchema $schema): void
    {
        $schema->alter('webhook_endpoints', static function (Blueprint $table): void {
            $table->boolean('allow_private_network')->default(false);
            $table->dropColumn('egress_profile');
        });
    }
}

## packages/webhooks/src/Internal/Schema/WebhooksSchemaComponent.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Schema;

use Chatom\Schema\Contracts\SchemaComponent;
use Chatom\Schema\Data\SchemaSpace;
use Chatom\Webhooks\Internal\Schema\Steps\V1;
use Chatom\Webhooks\Internal\Schema\Steps\V2;

/** Webhook endpoints and deliveries of every space, next to the space outbox they fan out from. */
final class WebhooksSchemaComponent implements SchemaComponent
{
    public function id(): string
    {
        return 'webhooks';
    }

    public function tables(): array
    {
        return ['webhook_endpoints', 'webhook_deliveries'];
    }

    public function steps(): array
    {
        return [
            '2026_10_01_000201_create_webhook_endpoints' => V1\CreateWebhookEndpoints::class,
            '2026_10_01_000202_create_webhook_deliveries' => V1\CreateWebhookDeliveries::class,
            '2026_10_03_000203_replace_private_network_flag' => V2\ReplacePrivateNetworkFlag::class,
        ];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function appliesTo(SchemaSpace $space): bool
    {
        return true;
    }
}

## packages/webhooks/src/Internal/Sections/EgressProfilesSection.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Webhooks\Internal\Services\EgressNetwork;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;

final class EgressProfilesSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks.egress';
    }

    public function settingsClass(): string
    {
        return EgressProfiles::class;
    }

    public function compile(ConfigReader $config): EgressProfiles
    {
        return new EgressProfiles(
            profiles: $config->each('profiles', static function (ConfigReader $entry, string $name): EgressProfile {
                if ($name === 'public' || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $name) !== 1) {
                    $entry->fail('', 'requires a valid profile name other than public');
                }

                $cidrs = $entry->stringList('allowed_private_cidrs', [], doc: 'Private CIDRs permitted by this profile; no overlap with always-denied networks.');
                $hosts = $entry->stringList('allowed_hosts', [], doc: 'Exact private destination hosts; an empty list imposes only the CIDR restriction.');

                foreach ($cidrs as $cidr) {
                    if (! EgressNetwork::validCidr($cidr) || EgressNetwork::overlapsDeny($cidr)) {
                        $entry->fail('allowed_private_cidrs', 'invalid CIDR or overlap with an always-denied network');
                    }
                }

                $hosts = array_map(strtolower(...), $hosts);

                foreach ($hosts as $host) {
                    if ((filter_var($host, FILTER_VALIDATE_IP) === false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false)
                        || str_contains($host, '*') || str_ends_with($host, '.') || in_array($host, EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
                        $entry->fail('allowed_hosts', 'requires an exact host outside the always-denied host set');
                    }
                }

                return new EgressProfile($name, $cidrs, $hosts);
            }, doc: 'Named operator-managed private egress profiles; public is implicit and reserved.'),
        );
    }
}

## packages/webhooks/src/Internal/Sections/WebhooksSection.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Sections;

use Chatom\Configuration\Contracts\ConfigReader;
use Chatom\Configuration\Contracts\ConfigSection;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;

final class WebhooksSection implements ConfigSection
{
    public function key(): string
    {
        return 'chatom-webhooks';
    }

    public function settingsClass(): string
    {
        return WebhookDeliveryPolicy::class;
    }

    public function compile(ConfigReader $config): WebhookDeliveryPolicy
    {
        $timeout = $config->int('timeout', 10, 1, 120, doc: 'HTTP timeout in seconds of one delivery request.');
        $lease = $config->int('lease_seconds', 40, 2, 3600, doc: 'Seconds a worker holds a delivery lease; must exceed timeout.');

        if ($lease <= $timeout) {
            $config->fail('lease_seconds', 'must be greater than timeout');
        }

        return new WebhookDeliveryPolicy(
            enabled: $config->bool('enabled', true, doc: 'Fan outbox events out to webhook endpoints.'),
            timeout: $timeout,
            leaseSeconds: $lease,
            maxAttempts: $config->int('max_attempts', 5, 1, 100, doc: 'Delivery attempts before a delivery is marked dead.'),
            backoff: $config->intList('backoff', [10, 30, 60, 300], 1, 86_400, doc: 'Retry delays in seconds by failed attempt; the last entry repeats.'),
            disableAfterFailures: $config->int('disable_after_failures', 10, 1, 1000, doc: 'Consecutive endpoint failures that deactivate the endpoint.'),
            retentionDays: $config->int('retention_days', 30, 1, 3650, doc: 'Days before dispatched outbox rows and terminal deliveries are pruned.'),
            replayWindowSeconds: $config->int('replay_window_seconds', 300, 1, 3600, doc: 'Accepted signature timestamp skew in seconds.'),
            rotationWindowSeconds: $config->int('rotation_window_seconds', 86_400, 60, 2_592_000, doc: 'Seconds the previous signing secret stays valid after rotation.'),
            maxRedirects: $config->int('max_redirects', 3, 0, 10, doc: 'HTTP redirects followed per delivery; 0 follows none.'),
            maxBodyBytes: $config->int('max_body_bytes', 262_144, 1024, 16_777_216, doc: 'Largest request body sent; larger deliveries are suppressed as payload_too_large.'),

        );
    }
}

## packages/webhooks/src/Internal/Services/DeliveryGate.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;

/**
 * Rechecks the current endpoint before any HTTP attempt. A revision, disable,
 * revocation, or scope change suppresses the snapshotted delivery.
 */
final class DeliveryGate
{
    public function __construct(
        private readonly WebhookEgress $egress,
        private readonly EgressProfiles $policy,
    ) {}

    public function denial(WebhookDelivery $delivery, WebhookEndpoint $endpoint): ?string
    {
        if ($endpoint->revoked_at !== null) {
            return SuppressionReason::EndpointRevoked->value;
        }

        if (! $endpoint->is_active) {
            return SuppressionReason::EndpointDisabled->value;
        }

        $snapshot = $delivery->destination_revision;
        $current = $endpoint->getKey().':'.(int) ($endpoint->revision ?? 1);

        if (is_string($snapshot) && $snapshot !== '' && $snapshot !== $current) {
            return SuppressionReason::DestinationRevised->value;
        }

        if (! in_array($delivery->event, $endpoint->events, true)) {
            return SuppressionReason::EventUnsubscribed->value;
        }

        if (! $this->scopeAllows($endpoint)) {
            return SuppressionReason::ScopeDenied->value;
        }

        return null;
    }

    public function scopeAllows(WebhookEndpoint $endpoint): bool
    {
        $scope = (string) ($endpoint->delivery_scope ?? DeliveryScope::Storage->value);

        if ($scope === DeliveryScope::TrustedGlobal->value) {
            return $this->finiteAllowlist($endpoint->scope_allowlist) !== [];
        }

        return ! (bool) $endpoint->allow_cross_scope;
    }

    /**
     * @return list<string>
     */
    public function finiteAllowlist(mixed $raw): array
    {
        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $ids = [];

        foreach ($raw as $id) {
            if (! is_string($id) || $id === '' || $id === '*' || str_contains($id, '*')) {
                return [];
            }

            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    public function egress(WebhookEndpoint $endpoint, ?string $url = null): EgressDecision
    {
        $profile = $this->policy->profile($endpoint->egress_profile);

        if ($profile === null) {
            return EgressDecision::deny(SuppressionReason::EgressProfileUnknown->value);
        }

        if ($profile->name !== 'public' && ((string) $endpoint->delivery_scope !== DeliveryScope::TrustedGlobal->value
            || $this->finiteAllowlist($endpoint->scope_allowlist) === [])) {
            return EgressDecision::deny(SuppressionReason::ScopeDenied->value);
        }

        return $this->egress->inspect(url: $url ?? (string) $endpoint->url, profile: $profile);
    }
}

## packages/webhooks/src/Internal/Services/EgressNetwork.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

/** Shared binary address policy for config compilation, delivery and diagnostics. */
final class EgressNetwork
{
    public const array ALWAYS_DENY_CIDRS = [
        // Special-use, loopback, link-local, documentation and multicast/reserved networks.
        // https://www.iana.org/assignments/iana-ipv4-special-registry/iana-ipv4-special-registry.xhtml
        // https://www.iana.org/assignments/iana-ipv6-special-registry/iana-ipv6-special-registry.xhtml
        '0.0.0.0/8', '127.0.0.0/8', '169.254.0.0/16', '192.0.0.0/24', '192.0.2.0/24',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', 'fe80::/10', 'ff00::/8', '100::/64', '2001:db8::/32', 'fec0::/10',
        // https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/instancedata-data-retrieval.html
        'fd00:ec2::254/128',
        // https://docs.aws.amazon.com/eks/latest/userguide/pod-identities.html
        'fd00:ec2::23/128',
        // https://docs.cloud.google.com/compute/docs/metadata/querying-metadata
        'fd20:ce::254/128',
        // https://www.alibabacloud.com/help/en/ecs/user-guide/view-instance-metadata/
        '100.100.100.200/32',
        // https://learn.microsoft.com/en-us/azure/virtual-network/what-is-ip-address-168-63-129-16
        '168.63.129.16/32',
        // https://docs.oracle.com/cloud-machine/latest/stcomputecs/ELUSE/GUID-D0905B84-1B6D-4058-BA3D-4F7385B062C1.htm
        '192.0.0.192/32',
    ];

    public const array ALWAYS_DENY_HOSTS = [
        // https://docs.cloud.google.com/compute/docs/metadata/querying-metadata
        'metadata.google.internal', 'metadata.goog',
        // https://cloud.tencent.com/document/product/213/4934
        'metadata.tencentyun.com',
        // https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/ec2-instance-metadata.html
        'instance-data', 'instance-data.ec2.internal',
    ];

    public static function normalize(string $ip): ?string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($ip);

        if (strlen($packed) === 16 && (
            substr($packed, 0, 12) === str_repeat("\0", 10)."\xff\xff"
            || (substr($packed, 0, 12) === str_repeat("\0", 12)
                && substr($packed, 12) !== str_repeat("\0", 4)
                && substr($packed, 12) !== "\0\0\0\x01")
        )) {
            $packed = substr($packed, 12);
        }

        return inet_ntop($packed);
    }

    /** @return array{string, int}|null packed network and prefix length */
    private static function network(string $cidr): ?array
    {
        $parts = explode('/', $cidr);

        if (count($parts) !== 2 || preg_match('/^(0|[1-9][0-9]{0,2})$/D', $parts[1]) !== 1
            || filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($parts[0]);
        $bits = (int) $parts[1];

        if ($bits > strlen($packed) * 8) {
            return null;
        }

        $normalized = inet_pton((string) self::normalize($parts[0]));

        if (strlen($normalized) !== strlen($packed)) {
            if ($bits < 96) {
                return null;
            }

            $bits -= 96;
            $packed = $normalized;
        }

        return [$packed, $bits];
    }

    public static function validCidr(string $cidr): bool
    {
        return self::network($cidr) !== null;
    }

    public static function contains(string $cidr, string $ip): bool
    {
        $network = self::network($cidr);
        $normalized = self::normalize($ip);

        return $network !== null && $normalized !== null
            && self::samePrefix(inet_pton($normalized), $network[0], $network[1]);
    }

    public static function overlapsDeny(string $cidr): bool
    {
        $network = self::network($cidr);

        if ($network === null) {
            return true;
        }

        foreach (self::ALWAYS_DENY_CIDRS as $denied) {
            $other = self::network($denied);

            if ($other !== null && self::samePrefix($network[0], $other[0], min($network[1], $other[1]))) {
                return true;
            }
        }

        return false;
    }

    public static function alwaysDenied(string $ip): bool
    {
        if (self::normalize($ip) === null) {
            return true;
        }

        foreach (self::ALWAYS_DENY_CIDRS as $cidr) {
            if (self::contains($cidr, $ip)) {
                return true;
            }
        }

        return false;
    }

    public static function publicAddress(string $ip): bool
    {
        $ip = self::normalize($ip);

        return $ip !== null && ! self::contains('100.64.0.0/10', $ip)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function samePrefix(string $packed, string $network, int $bits): bool
    {
        if (strlen($packed) !== strlen($network)) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }
}

## packages/webhooks/src/Internal/Services/EgressProfileDoctorSlice.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Diagnostics\Contracts\HealthCheck;
use Chatom\Diagnostics\Data\DoctorFinding;
use Chatom\Spaces\Space;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;

final readonly class EgressProfileDoctorSlice implements HealthCheck
{
    public function __construct(private EgressProfiles $policy, private DnsResolver $dns) {}

    public function code(): string
    {
        return 'DOC-EGRESS';
    }

    public function slice(Space $space): array
    {
        $findings = [];

        foreach ($this->policy->profiles as $profile) {
            foreach ($profile->hosts as $host) {
                $literal = EgressNetwork::normalize($host);
                $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
                $valid = $addresses !== [] && ! in_array($host, EgressNetwork::ALWAYS_DENY_HOSTS, true);

                foreach ($addresses as $ip) {
                    $covered = false;

                    foreach ($profile->cidrs as $cidr) {
                        $covered = $covered || EgressNetwork::contains($cidr, $ip);
                    }

                    $valid = $valid && $covered && ! EgressNetwork::alwaysDenied($ip);
                }

                if (! $valid) {
                    $findings[] = new DoctorFinding(
                        code: 'DOC-EGRESS-001',
                        severity: 'error',
                        slice: $this->code(),
                        message: 'Egress profile ['.$profile->name.'] has an unresolved or disallowed host.',
                        remediation: 'Check chatom-webhooks.egress.profiles and its DNS answers against allowed_private_cidrs.',
                    );
                }
            }
        }

        return [$findings, ['profile_count' => count($this->policy->profiles)]];
    }
}

## packages/webhooks/src/Internal/Services/EndpointAudience.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;
use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

/**
 * Create, update, disable, revoke, and rotate an endpoint. Scope and URL
 * changes bump the destination revision so older deliveries are suppressed.
 */
final class EndpointAudience
{
    public function __construct(
        private readonly DeliveryGate $gate,
        private readonly WebhookEgress $egress,
        private readonly AuditRecorder $audits,
        private readonly WebhookDeliveryPolicy $policy,
        private readonly EgressProfiles $profiles,
    ) {}

    /**
     * @param  list<string>  $events
     * @param  list<string>|null  $dataAllowlist
     * @param  list<string>|null  $scopeAllowlist
     */
    public function create(
        string $url,
        array $events,
        string $secret,
        DeliveryScope $scope,
        ?string $space = null,
        ?string $storageConnection = null,
        ?array $dataAllowlist = null,
        ?array $scopeAllowlist = null,
    ): WebhookEndpoint {
        $this->assertEvents($events);
        $this->assertSecret($secret);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: $scopeAllowlist,
        );
        $this->assertUrl(url: $url, profile: EgressProfile::public());

        $storageSpace = app(SpaceDefinitions::class)->get(SpaceId::from($space ?? 'default'));

        $endpoint = WebhookStorage::endpoint($storageSpace)->newQuery()->create([
            'url' => $url,
            'events' => $events,
            'data_allowlist' => $dataAllowlist,
            'signing_secret' => $secret,
            'secret_version' => 1,
            'is_active' => true,
            'revision' => 1,
            'space' => $space ?? 'default',
            'storage_connection' => $storageConnection,
            'delivery_scope' => $scope->value,
            'scope_allowlist' => $allowlist,
            'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
            'egress_profile' => null,
        ]);
        $this->auditEndpoint($endpoint, 'created');

        return $endpoint;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public function update(WebhookEndpoint $endpoint, array $changes): WebhookEndpoint
    {
        $scope = isset($changes['delivery_scope'])
            ? DeliveryScope::from((string) $changes['delivery_scope'])
            : DeliveryScope::from((string) ($endpoint->delivery_scope ?? DeliveryScope::Storage->value));
        $events = $changes['events'] ?? $endpoint->events;
        $url = isset($changes['url']) ? (string) $changes['url'] : (string) $endpoint->url;
        $scopeAllowlist = array_key_exists('scope_allowlist', $changes)
            ? $changes['scope_allowlist']
            : $endpoint->scope_allowlist;

        if (! is_array($events)) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        /** @var list<string> $events */
        $this->assertEvents($events);
        $allowlist = $this->assertScope(
            scope: $scope,
            scopeAllowlist: is_array($scopeAllowlist) ? $scopeAllowlist : null,
        );

        if ($this->profile($endpoint->egress_profile)->name !== 'public' && $scope !== DeliveryScope::TrustedGlobal) {
            throw new InvalidArgumentException('private_egress_requires_trusted_global');
        }

        $this->assertUrl(
            url: $url,
            profile: $this->profile($endpoint->egress_profile),
        );

        $endpoint->forceFill([
            'url' => $url,
            'events' => $events,
            'data_allowlist' => array_key_exists('data_allowlist', $changes)
                ? $changes['data_allowlist']
                : $endpoint->data_allowlist,
            'delivery_scope' => $scope->value,
            'scope_allowlist' => $allowlist,
            'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
            'storage_connection' => array_key_exists('storage_connection', $changes)
                ? $changes['storage_connection']
                : $endpoint->storage_connection,
            'space' => array_key_exists('space', $changes) ? $changes['space'] : $endpoint->space,
            'revision' => ((int) $endpoint->revision) + 1,
        ])->save();

        $updated = $endpoint->refresh();
        $this->auditEndpoint($updated, 'rescope');

        return $updated;
    }

    public function assignEgressProfile(WebhookEndpoint $endpoint, ?string $profile, ActorRef $by, bool $operator = false): WebhookEndpoint
    {
        return $endpoint->getConnection()->transaction(function () use ($endpoint, $profile, $by, $operator): WebhookEndpoint {
            /** @var WebhookEndpoint $current */
            $current = $endpoint->newQuery()->lockForUpdate()->findOrFail($endpoint->getKey());

            if (! $operator && ! Gate::allows('chatom.webhooks.manage-egress', [$current, $profile])) {
                throw new AuthorizationException('egress_profile_assignment_denied');
            }

            $resolved = $this->profile($profile);

            if ($resolved->name !== 'public' && ((string) $current->delivery_scope !== DeliveryScope::TrustedGlobal->value
                || $this->gate->finiteAllowlist($current->scope_allowlist) === [])) {
                throw new InvalidArgumentException('private_egress_requires_trusted_global');
            }

            $from = $current->egress_profile;
            $current->forceFill(['egress_profile' => $profile, 'revision' => ((int) $current->revision) + 1])->save();
            $this->audits->record(new AuditRecord(
                action: AuditAction::Endpoint,
                actor: $by,
                target: ['endpoint_id' => (string) $current->getKey(), 'from' => $from, 'to' => $profile],
                outcome: 'egress_profile_changed',
                occurredAt: new DateTimeImmutable,
            ));

            return $endpoint->refresh();
        });
    }

    private function profile(?string $name): EgressProfile
    {
        return $this->profiles->profile($name) ?? throw new InvalidArgumentException('egress_profile_unknown');
    }

    public function disable(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $endpoint->forceFill(['is_active' => false])->save();
        $disabled = $endpoint->refresh();
        $this->auditEndpoint($disabled, 'disabled');

        return $disabled;
    }

    public function revoke(WebhookEndpoint $endpoint): WebhookEndpoint
    {
        $endpoint->forceFill([
            'is_active' => false,
            'revoked_at' => now(),
        ])->save();
        $revoked = $endpoint->refresh();
        $this->auditEndpoint($revoked, 'revoked');

        return $revoked;
    }

    public function rotateSecret(WebhookEndpoint $endpoint, string $secret): WebhookEndpoint
    {
        $this->assertSecret($secret);
        $version = (int) ($endpoint->secret_version ?? 1);

        $endpoint->forceFill([
            'previous_signing_secret' => $endpoint->signing_secret,
            'previous_secret_version' => $version,
            'previous_secret_expires_at' => now()->addSeconds($this->policy->rotationWindowSeconds),
            'signing_secret' => $secret,
            'secret_version' => $version + 1,
            'revision' => ((int) $endpoint->revision) + 1,
        ])->save();

        return $endpoint->refresh();
    }

    private function auditEndpoint(WebhookEndpoint $endpoint, string $outcome): void
    {
        $this->audits->record(new AuditRecord(
            action: AuditAction::Endpoint,
            actor: ActorRef::of('system', 'endpoint'),
            target: [
                'endpoint_id' => (string) $endpoint->getKey(),
                'action' => $outcome,
            ],
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
        ));
    }

    /**
     * @param  list<string>  $events
     */
    private function assertEvents(array $events): void
    {
        if ($events === []) {
            throw new InvalidArgumentException('event_allowlist_required');
        }

        foreach ($events as $event) {
            if ($event === '') {
                throw new InvalidArgumentException('event_allowlist_required');
            }
        }
    }

    private function assertSecret(string $secret): void
    {
        if ($secret === '') {
            throw new InvalidArgumentException('secret_required');
        }
    }

    /**
     * @param  list<string>|null  $scopeAllowlist
     * @return list<string>|null
     */
    private function assertScope(DeliveryScope $scope, ?array $scopeAllowlist): ?array
    {
        if ($scope !== DeliveryScope::TrustedGlobal) {
            return null;
        }

        $finite = $this->gate->finiteAllowlist($scopeAllowlist);

        if ($finite === []) {
            throw new InvalidArgumentException('finite_scope_required');
        }

        return $finite;
    }

    private function assertUrl(string $url, EgressProfile $profile): void
    {
        $decision = $this->egress->inspect(url: $url, profile: $profile);

        if (! $decision->allowed) {
            throw new InvalidArgumentException((string) $decision->reason);
        }
    }
}

## packages/webhooks/src/Internal/Services/WebhookEgress.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Settings\EgressProfile;

/**
 * HTTPS egress policy. DNS is injected so checks never open a socket themselves.
 * Every non-public address needs an explicit profile; metadata is always denied.
 * A second resolution that differs is treated as rebinding.
 */
final class WebhookEgress
{
    public function __construct(
        private readonly DnsResolver $dns,
    ) {}

    public function inspect(string $url, EgressProfile $profile): EgressDecision
    {
        $parsed = $this->parse($url);

        if ($parsed instanceof EgressDecision) {
            return $parsed;
        }

        if (in_array($parsed['host'], EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
            return EgressDecision::deny(SuppressionReason::AddressDenied->value);
        }

        $first = $this->classify(host: $parsed['host'], profile: $profile);

        if ($first instanceof EgressDecision) {
            return $first;
        }

        $second = $this->classify(host: $parsed['host'], profile: $profile);

        if ($second instanceof EgressDecision) {
            return $second;
        }

        if ($first !== $second) {
            return EgressDecision::deny(SuppressionReason::RebindingDenied->value);
        }

        $pin = $first[0];
        $port = $parsed['port'];
        $authority = str_contains($parsed['host'], ':') ? '['.$parsed['host'].']' : $parsed['host'];
        $normalized = 'https://'.$authority.($port === 443 ? '' : ':'.$port).$parsed['path'];

        return EgressDecision::allow(url: $normalized, host: $parsed['host'], port: $port, pin: $pin);
    }

    /**
     * @return array{host: string, port: int, path: string}|EgressDecision
     */
    private function parse(string $url): array|EgressDecision
    {
        if (str_contains($url, '@')) {
            return EgressDecision::deny(SuppressionReason::UserinfoDenied->value);
        }

        if (preg_match('/[\s\\\\]/', $url) === 1 || str_contains($url, '%00')) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return EgressDecision::deny(SuppressionReason::UserinfoDenied->value);
        }

        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';

        if ($scheme !== 'https') {
            return EgressDecision::deny(SuppressionReason::SchemeDenied->value);
        }

        $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
        $host = trim($host, '[]');

        if ($host === '' || str_ends_with($host, '.') || preg_match('/^\d+$/', $host) === 1 || preg_match('/(^|\.)0\d/', $host) === 1) {
            return EgressDecision::deny(SuppressionReason::UrlAmbiguous->value);
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : 443;

        if ($port !== 443) {
            return EgressDecision::deny(SuppressionReason::PortDenied->value);
        }

        $path = (string) ($parts['path'] ?? '/');

        if (isset($parts['query']) && $parts['query'] !== '') {
            $path .= '?'.$parts['query'];
        }

        return ['host' => $host, 'port' => $port, 'path' => $path];
    }

    /**
     * @return list<string>|EgressDecision
     */
    private function classify(string $host, EgressProfile $profile): array|EgressDecision
    {
        $literal = $this->literal($host);
        $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
        $addresses = array_values(array_unique($addresses));
        sort($addresses);

        if ($addresses === []) {
            return EgressDecision::deny(SuppressionReason::DnsFailed->value);
        }

        foreach ($addresses as $ip) {
            if (EgressNetwork::alwaysDenied($ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }

            if (! EgressNetwork::publicAddress($ip) && ! $this->profileAllows($profile, $host, $ip)) {
                return EgressDecision::deny(SuppressionReason::AddressDenied->value);
            }
        }

        return $addresses;
    }

    private function literal(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $host;
    }

    private function profileAllows(EgressProfile $profile, string $host, string $ip): bool
    {
        if ($profile->name === 'public' || ($profile->hosts !== [] && ! in_array($host, $profile->hosts, true))) {
            return false;
        }

        foreach ($profile->cidrs as $cidr) {
            if (EgressNetwork::contains($cidr, $ip)) {
                return true;
            }
        }

        return false;
    }
}

## packages/webhooks/src/Internal/Settings/EgressProfile.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

/** Compiled operator configuration; endpoints may reference only its name. */
final readonly class EgressProfile
{
    /**
     * @param  list<string>  $cidrs
     * @param  list<string>  $hosts
     */
    public function __construct(
        public string $name,
        public array $cidrs,
        public array $hosts,
    ) {}

    public static function public(): self
    {
        return new self('public', [], []);
    }
}

## packages/webhooks/src/Internal/Settings/EgressProfiles.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Settings;

final readonly class EgressProfiles
{
    /** @param array<string, EgressProfile> $profiles */
    public function __construct(public array $profiles) {}

    public function profile(?string $name): ?EgressProfile
    {
        return $name === null || $name === 'public' ? EgressProfile::public() : ($this->profiles[$name] ?? null);
    }
}

## packages/webhooks/src/Models/Internal/WebhookEndpoint.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Models\Internal;

use Chatom\Configuration\Data\StorageSettings;
use Chatom\Support\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A subscriber endpoint receiving signed webhook deliveries for the events it
 * is subscribed to.
 *
 * @property string|null $space
 * @property string|null $storage_connection
 * @property string $url
 * @property array<int, string> $events
 * @property list<string>|null $data_allowlist
 * @property list<string>|null $scope_allowlist
 * @property string $signing_secret
 * @property string|null $previous_signing_secret
 * @property int $secret_version
 * @property int|null $previous_secret_version
 * @property bool $is_active
 * @property int $revision
 * @property string|null $delivery_scope
 * @property bool $allow_cross_scope
 * @property string|null $egress_profile
 * @property Carbon|null $revoked_at
 * @property Carbon|null $previous_secret_expires_at
 * @property Carbon|null $last_triggered_at
 * @property int $failure_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
class WebhookEndpoint extends Model
{
    use HasChatomKey;

    protected $guarded = [];

    protected $hidden = [
        'signing_secret',
        'previous_signing_secret',
    ];

    public function getTable(): string
    {
        return $this->table ?? static::chatomSettings(StorageSettings::class)->table('webhook_endpoints');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        /** @var class-string<WebhookDelivery> $related */
        $related = static::chatomSettings(StorageSettings::class)->model('webhook_delivery');

        return $this->hasMany(related: $related, foreignKey: 'endpoint_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'data_allowlist' => 'array',
            'scope_allowlist' => 'array',
            'signing_secret' => 'encrypted',
            'previous_signing_secret' => 'encrypted',
            'is_active' => 'boolean',
            'allow_cross_scope' => 'boolean',
            'egress_profile' => 'string',
            'revision' => 'integer',
            'secret_version' => 'integer',
            'previous_secret_version' => 'integer',
            'failure_count' => 'integer',
            'last_triggered_at' => 'datetime',
            'revoked_at' => 'datetime',
            'previous_secret_expires_at' => 'datetime',
        ];
    }
}

## packages/webhooks/src/WebhooksPlugin.php
<?php

declare(strict_types=1);

namespace Chatom\Webhooks;

use Chatom\Attributes\Spi;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Webhooks\Enums\Internal\SuppressionReason;
use Chatom\Webhooks\Internal\Console\EgressProfileCommand;
use Chatom\Webhooks\Internal\Console\RedriveCommand;
use Chatom\Webhooks\Internal\Console\RelayCommand;
use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
use Chatom\Webhooks\Internal\Sections\EgressProfilesSection;
use Chatom\Webhooks\Internal\Sections\WebhooksSection;
use Chatom\Webhooks\Internal\Sections\WebhookStorageSection;
use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
use Chatom\Webhooks\Internal\Services\WebhookFanout;
use Chatom\Webhooks\Legacy\Internal\WebhookBacklogDoctorSlice;
use Chatom\Webhooks\Legacy\Internal\WebhookDeliveryPruner;
use Chatom\Webhooks\Legacy\Internal\WebhookPurgeGuard;
use Chatom\Webhooks\Legacy\Internal\WebhookWorkerDoctorSlice;

/** Webhook schema, durable fanout, retention, diagnostics and bounded telemetry labels. */
#[Spi(kind: Spi::CALL, since: '1.0')]
final class WebhooksPlugin implements Plugin
{
    public const string ID = 'chatom.webhooks';

    public const array CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class, EgressProfilesSection::class];

    public function manifest(): PluginManifest
    {
        return new PluginManifest(id: self::ID, package: 'axiomasoft/chatom-webhooks');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar
            ->config(...self::CONFIG_SECTIONS)
            ->schema(WebhooksSchemaComponent::class)
            ->spaceEntity('webhook_endpoint', 'WebhookEndpoint', WebhookStorageSection::MODEL_DEFAULTS['webhook_endpoint'])
            ->spaceEntity('webhook_delivery', 'WebhookDelivery', WebhookStorageSection::MODEL_DEFAULTS['webhook_delivery'])
            ->outboxConsumer(WebhookFanout::class)
            ->purgeMember(WebhookPurgeGuard::class)
            ->pruner(WebhookDeliveryPruner::class)
            ->healthCheck(WebhookBacklogDoctorSlice::class)
            ->healthCheck(WebhookWorkerDoctorSlice::class)
            ->healthCheck(EgressProfileDoctorSlice::class)
            ->telemetryLabels('failure_class', ...array_column(SuppressionReason::cases(), 'value'))
            ->commands(RelayCommand::class, RedriveCommand::class, EgressProfileCommand::class);
    }
}

## packages/webhooks/tests/Feature/EgressProfileManagementTest.php
<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Contracts\AuditRecorder;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', ['corp' => [
        'allowed_private_cidrs' => ['10.20.0.0/16'], 'allowed_hosts' => ['hooks.internal'],
    ]]);
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        public function resolve(string $host): array
        {
            return $host === 'hooks.internal' ? ['10.20.1.5'] : ['93.184.216.34'];
        }
    });
});

function profileEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'test-profile-secret', 'is_active' => true, 'revision' => 1,
        'delivery_scope' => 'trusted_global', 'scope_allowlist' => ['default'], 'allow_cross_scope' => true,
    ], $attributes));
}

function profileDelivery(WebhookEndpoint $endpoint): WebhookDelivery
{
    return WebhookDelivery::query()->create([
        'endpoint_id' => $endpoint->getKey(), 'event' => 'message.created', 'event_id' => 'profile-evt',
        'destination_revision' => $endpoint->getKey().':'.$endpoint->revision, 'payload' => [],
        'status' => 'pending', 'attempts' => 0, 'next_retry_at' => now(),
    ]);
}

it('denies profile assignment without an ability and makes no endpoint or audit write', function (): void {
    $endpoint = profileEndpoint();
    $before = app(AuditRecorder::class)->recorded();

    expect(fn () => app(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('user', 'owner')))
        ->toThrow(AuthorizationException::class);
    expect($endpoint->refresh()->egress_profile)->toBeNull()
        ->and($endpoint->revision)->toBe(1)
        ->and(app(AuditRecorder::class)->recorded())->toEqual($before);
});

it('checks the ability on the locked endpoint and records one profile transition', function (): void {
    $endpoint = profileEndpoint();
    Gate::define('chatom.webhooks.manage-egress', function (?object $user, WebhookEndpoint $checked, ?string $profile) use ($endpoint): bool {
        return $checked->getKey() === $endpoint->getKey() && $profile === 'corp';
    });

    app(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('user', 'owner'));
    $records = app(AuditRecorder::class)->recorded();

    expect($endpoint->egress_profile)->toBe('corp')->and($endpoint->revision)->toBe(2)
        ->and($records)->toHaveCount(1)->and($records[0]->outcome)->toBe('egress_profile_changed')
        ->and($records[0]->target)->toBe(['endpoint_id' => (string) $endpoint->getKey(), 'from' => null, 'to' => 'corp'])
        ->and($records[0]->actor)->toEqual(ActorRef::of('user', 'owner'));

    // Ordinary endpoint changes cannot assign a profile.
    app(EndpointAudience::class)->update($endpoint, ['egress_profile' => 'public']);
    expect($endpoint->refresh()->egress_profile)->toBe('corp');
});

it('rolls the profile revision back if audit recording fails', function (): void {
    $endpoint = profileEndpoint();
    app()->instance(AuditRecorder::class, new class implements AuditRecorder
    {
        public function record(AuditRecord $record): void
        {
            throw new RuntimeException('audit_unavailable');
        }

        public function recorded(): array
        {
            return [];
        }
    });

    expect(fn () => app(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true))
        ->toThrow(RuntimeException::class, 'audit_unavailable');
    expect($endpoint->refresh()->egress_profile)->toBeNull()->and($endpoint->revision)->toBe(1);
});

it('assigns and clears profiles through the operator command with its audit actor', function (): void {
    $endpoint = profileEndpoint();
    $this->artisan('chatom:webhooks:egress-profile', ['endpoint' => $endpoint->getKey(), 'profile' => 'corp'])->assertExitCode(0);
    expect($endpoint->refresh()->egress_profile)->toBe('corp');
    $this->artisan('chatom:webhooks:egress-profile', ['endpoint' => $endpoint->getKey(), '--clear' => true])->assertExitCode(0);
    $records = app(AuditRecorder::class)->recorded();

    expect($endpoint->refresh()->egress_profile)->toBeNull()->and($endpoint->revision)->toBe(3)
        ->and($records)->toHaveCount(2)->and($records[1]->actor)->toEqual(ActorRef::of('system', 'cli'))
        ->and($records[1]->target['from'])->toBe('corp')->and($records[1]->target['to'])->toBeNull();
});

it('refuses unknown profiles and invalid command arguments without writes', function (): void {
    $endpoint = profileEndpoint();
    foreach ([['profile' => 'missing'], [], ['profile' => 'corp', '--clear' => true]] as $args) {
        $this->artisan('chatom:webhooks:egress-profile', ['endpoint' => $endpoint->getKey(), ...$args])->assertExitCode(1);
    }
    expect($endpoint->refresh()->revision)->toBe(1)->and(app(AuditRecorder::class)->recorded())->toBe([]);
});

it('suppresses unknown or untrusted private profiles before HTTP', function (array $changes, string $reason): void {
    Http::fake();
    $delivery = profileDelivery(profileEndpoint(['egress_profile' => 'corp', ...$changes]));
    (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));

    expect($delivery->refresh()->failure_class)->toBe($reason)->and($delivery->status)->toBe('suppressed');
    Http::assertNothingSent();
})->with([
    [['egress_profile' => 'missing'], 'egress_profile_unknown'],
    [['delivery_scope' => 'storage', 'allow_cross_scope' => false], 'scope_denied'],
    [['scope_allowlist' => ['*']], 'scope_denied'],
]);

it('denies private assignment unless the endpoint has trusted finite scope', function (): void {
    $endpoint = profileEndpoint(['scope_allowlist' => ['*']]);
    expect(fn () => app(EndpointAudience::class)->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true))
        ->toThrow(InvalidArgumentException::class);
    expect($endpoint->refresh()->revision)->toBe(1)->and(app(AuditRecorder::class)->recorded())->toBe([]);
});

it('suppresses redirects to metadata even with an assigned private profile', function (string $destination): void {
    Http::fake(['https://hooks.test/*' => Http::response('', 307, ['Location' => $destination])]);
    $delivery = profileDelivery(profileEndpoint(['egress_profile' => 'corp']));
    (new DeliverWebhook((string) $delivery->getKey()))->handle(app(WebhookDispatcher::class));

    expect($delivery->refresh()->failure_class)->toBe('address_denied')->and($delivery->status)->toBe('suppressed');
    Http::assertSentCount(1);
})->with(['https://169.254.169.254/latest/meta-data', 'https://168.63.129.16/', 'https://metadata.google.internal/']);

it('checks profile DNS without disclosing resolved addresses and reports failures', function (array $answers, int $errors): void {
    app()->instance(DnsResolver::class, new class($answers) implements DnsResolver
    {
        public function __construct(private array $answers) {}

        public function resolve(string $host): array
        {
            return $this->answers;
        }
    });
    $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));
    [$findings] = app(EgressProfileDoctorSlice::class)->slice($space);
    expect($findings)->toHaveCount($errors);
    foreach ($findings as $finding) {
        expect($finding->severity)->toBe('error');
        foreach ($answers as $answer) {
            expect($finding->message)->not->toContain($answer);
        }
    }
})->with([[['10.20.1.5'], 0], [['10.21.0.1'], 1], [['169.254.169.254'], 1], [[], 1], [['10.20.1.5', '93.184.216.34'], 1]]);

it('reports healthy egress when no profiles are configured', function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', []);
    [$findings, $facts] = app(EgressProfileDoctorSlice::class)->slice(app(SpaceDefinitions::class)->get(SpaceId::from('default')));
    expect($findings)->toBe([])->and($facts['profile_count'])->toBe(0);
});

## packages/webhooks/tests/Feature/MigrationReversibilityTest.php
<?php

declare(strict_types=1);

use Chatom\Schema\Internal\Data\CompiledSchema;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reversibility of the schema steps is checked WITHOUT RefreshDatabase on
 * purpose: that trait wraps each test in a transaction, and SQLite refuses to
 * VACUUM (which migrate:fresh issues) inside one. Here migrate runs outside any
 * transaction, so rollback/fresh exercise the real down() methods.
 */
function defaultSpaceTable(string $logical): string
{
    return app(CompiledSchema::class)->space('default')->table($logical);
}

it('rolls every default-space table back via down() then rebuilds via fresh', function (): void {
    $channels = defaultSpaceTable('channels');
    $deliveries = defaultSpaceTable('webhook_deliveries');

    Artisan::call('migrate', ['--database' => 'testing']);
    expect(Schema::hasTable($channels))->toBeTrue()
        ->and(Schema::hasTable($deliveries))->toBeTrue();

    Artisan::call('migrate:rollback', ['--database' => 'testing']);
    expect(Schema::hasTable($channels))->toBeFalse()
        ->and(Schema::hasTable($deliveries))->toBeFalse();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    expect(Schema::hasTable($channels))->toBeTrue()
        ->and(Schema::hasTable($deliveries))->toBeTrue();
});

it('rolls the receipt step back without dropping messages', function (): void {
    $receipts = defaultSpaceTable('receipts');
    $messages = defaultSpaceTable('messages');

    Artisan::call('migrate:fresh', ['--database' => 'testing']);

    expect(Schema::hasTable($receipts))->toBeTrue()
        ->and(Schema::hasTable($messages))->toBeTrue();

    $step = collect(app(CompiledSchema::class)->plan('default'))->first(static fn ($planned): bool => str_ends_with($planned->step, '_create_receipts'));
    $runner = app(SchemaStepRunner::class);
    $runner->down($step->space, $step->component, $step->step);

    expect(Schema::hasTable($receipts))->toBeFalse()
        ->and(Schema::hasTable($messages))->toBeTrue()
        ->and(collect(Schema::getIndexes($messages))->contains(
            fn (array $index): bool => ($index['unique'] ?? false) === true
                && in_array('client_message_id', $index['columns'], true),
        ))->toBeTrue();

    $runner->up($step->space, $step->component, $step->step);

    expect(Schema::hasTable($receipts))->toBeTrue()
        ->and(Schema::hasTable($messages))->toBeTrue();

    Artisan::call('migrate:fresh', ['--database' => 'testing']);
});

it('discards old private grants and never restores them when the egress step rolls back', function (): void {
    Artisan::call('migrate:fresh', ['--database' => 'testing']);
    $runner = app(SchemaStepRunner::class);
    $step = '2026_10_03_000203_replace_private_network_flag';
    $table = defaultSpaceTable('webhook_endpoints');
    $endpoint = WebhookEndpoint::query()->create([
        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
        'signing_secret' => 'migration-secret', 'egress_profile' => 'corp',
    ]);

    $runner->down('default', 'webhooks', $step);
    expect(Schema::hasColumn($table, 'egress_profile'))->toBeFalse()
        ->and((bool) DB::table($table)->where('id', $endpoint->getKey())->value('allow_private_network'))->toBeFalse();
    DB::table($table)->where('id', $endpoint->getKey())->update(['allow_private_network' => true]);

    $runner->up('default', 'webhooks', $step);
    expect(Schema::hasColumn($table, 'allow_private_network'))->toBeFalse()
        ->and(DB::table($table)->where('id', $endpoint->getKey())->value('egress_profile'))->toBeNull();
});

## packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php
<?php

declare(strict_types=1);

use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Enums\Internal\DeliveryScope;
use Chatom\Webhooks\Internal\Jobs\DeliverWebhook;
use Chatom\Webhooks\Internal\Services\DeliveryGate;
use Chatom\Webhooks\Internal\Services\EndpointAudience;
use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

function securityDns(array $map): void
{
    app()->instance(DnsResolver::class, new class($map) implements DnsResolver
    {
        /** @param  array<string, list<string>>  $map */
        public function __construct(private array $map) {}

        public function resolve(string $host): array
        {
            $addresses = $this->map[$host] ?? ['93.184.216.34'];

            if (isset($this->map['__calls'])) {
                return $addresses;
            }

            return $addresses;
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);
    app()->forgetInstance(EndpointAudience::class);
}

function securityEndpoint(array $attributes = []): WebhookEndpoint
{
    return WebhookEndpoint::query()->create(array_merge([
        'space' => 'default',
        'url' => 'https://hooks.test/receive',
        'events' => ['message.created'],
        'signing_secret' => 'topsecret',
        'is_active' => true,
        'delivery_scope' => 'storage',
        'revision' => 1,
        'secret_version' => 1,
    ], $attributes));
}

function securityDelivery(WebhookEndpoint $endpoint, array $attributes = []): WebhookDelivery
{
    return WebhookDelivery::query()->create(array_merge([
        'endpoint_id' => $endpoint->getKey(),
        'event' => 'message.created',
        'event_id' => 'evt-1',
        'destination_revision' => $endpoint->getKey().':'.$endpoint->revision,
        'payload' => [
            'message_id' => 'm-1',
            'viewer' => ['id' => 'hidden'],
            'unread_count' => 4,
        ],
        'status' => 'pending',
        'attempts' => 0,
        'next_retry_at' => now(),
    ], $attributes));
}

function securityDeliver(WebhookDelivery $delivery): void
{
    (new DeliverWebhook(deliveryId: (string) $delivery->getKey()))
        ->handle(app(WebhookDispatcher::class));
}

it('suppresses non-https, userinfo, and ambiguous urls before any request', function (string $url, string $reason): void {
    Http::fake();
    securityDns([]);
    $endpoint = securityEndpoint(['url' => $url]);
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe($reason);
    Http::assertNothingSent();
})->with([
    ['http://hooks.test/receive', 'scheme_denied'],
    ['https://user:pass@hooks.test/receive', 'userinfo_denied'],
    ['https://hooks.test/receive extra', 'url_ambiguous'],
]);

it('suppresses loopback, private, reserved, and mixed answers', function (array $answers): void {
    Http::fake();
    securityDns(['hooks.test' => $answers]);
    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('address_denied');
    Http::assertNothingSent();
})->with([
    [['127.0.0.1']],
    [['10.1.2.3']],
    [['169.254.169.254']],
    [['192.0.2.10']],
    [['93.184.216.34', '127.0.0.1']],
]);

it('suppresses a destination that rebinds between resolutions', function (): void {
    Http::fake();
    app()->instance(DnsResolver::class, new class implements DnsResolver
    {
        private int $calls = 0;

        public function resolve(string $host): array
        {
            $this->calls++;

            return $this->calls === 1 ? ['93.184.216.34'] : ['93.184.216.35'];
        }
    });
    app()->forgetInstance(WebhookEgress::class);
    app()->forgetInstance(DeliveryGate::class);

    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('rebinding_denied');
    Http::assertNothingSent();
});

it('suppresses a redirect onto a private address and a hop past the limit', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    securityDns([
        'hooks.test' => ['93.184.216.34'],
        'evil.test' => ['10.0.0.8'],
        'ok.test' => ['93.184.216.34'],
    ]);
    Http::fake([
        'https://hooks.test/receive' => Http::response('', 307, ['Location' => 'https://evil.test/hook']),
    ]);

    $endpoint = securityEndpoint();
    $delivery = securityDelivery($endpoint);
    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('address_denied');
});

it('suppresses a redirect past the configured hop limit', function (): void {
    ChatomConfig::set('chatom-webhooks.max_redirects', 1);
    securityDns([
        'hooks.test' => ['93.184.216.34'],
        'ok.test' => ['93.184.216.34'],
    ]);
    Http::fake([
        'https://hooks.test/*' => Http::response('', 307, ['Location' => 'https://ok.test/a']),
        'https://ok.test/*' => Http::response('', 307, ['Location' => 'https://ok.test/b']),
    ]);

    $delivery = securityDelivery(securityEndpoint(), ['event_id' => 'evt-2']);
    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('suppressed')
        ->and($delivery->failure_class)->toBe('redirect_limit');
});

it('allows a trusted-global endpoint onto a private address only after profile assignment', function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', ['corp' => ['allowed_private_cidrs' => ['10.0.0.0/24'], 'allowed_hosts' => ['hooks.internal']]]);
    securityDns(['hooks.internal' => ['10.0.0.8']]);
    Http::fake(['https://hooks.internal/*' => Http::response('', 200)]);

    $endpoint = app(EndpointAudience::class)->create(
        url: 'https://hooks.test/receive',
        events: ['message.created'],
        secret: 'topsecret',
        scope: DeliveryScope::TrustedGlobal,
        scopeAllowlist: ['default'],
    );
    $audience = app(EndpointAudience::class);
    $audience->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true);
    $audience->update($endpoint, ['url' => 'https://hooks.internal/receive']);
    $delivery = securityDelivery($endpoint);

    securityDeliver($delivery);

    expect($delivery->refresh()->status)->toBe('delivered');
    Http::assertSentCount(1);
});

it('suppresses disabled, revoked, revised, and re-scoped endpoints before send', function (): void {
    Http::fake();
    securityDns([]);
    $audience = app(EndpointAudience::class);

    $disabled = securityEndpoint();
    $audience->disable($disabled);
    $disabledDelivery = securityDelivery($disabled);
    securityDeliver($disabledDelivery);
    expect($disabledDelivery->refresh()->failure_class)->toBe('endpoint_disabled');

    $revoked = securityEndpoint(['url' => 'https://hooks.test/revoked']);
    $audience->revoke($revoked);
    $revokedDelivery = securityDelivery($revoked, ['event_id' => 'evt-r']);
    securityDeliver($revokedDelivery);
    expect($revokedDelivery->refresh()->failure_class)->toBe('endpoint_revoked');

    $revised = securityEndpoint(['url' => 'https://hooks.test/revised']);
    $revisedDelivery = securityDelivery($revised, ['event_id' => 'evt-v']);
    $revised->forceFill(['revision' => 2])->save();
    securityDeliver($revisedDelivery);
    expect($revisedDelivery->refresh()->failure_class)->toBe('destination_revised');

    $rescope = securityEndpoint(['url' => 'https://hooks.test/scope']);
    $rescopeDelivery = securityDelivery($rescope, [
        'event_id' => 'evt-s',
        'destination_revision' => $rescope->getKey().':2',
    ]);
    $rescope->forceFill([
        'revision' => 2,
        'delivery_scope' => 'trusted_global',
        'scope_allowlist' => null,
        'allow_cross_scope' => true,
    ])->save();
    securityDeliver($rescopeDelivery);
    expect($rescopeDelivery->refresh()->failure_class)->toBe('scope_denied');

    Http::assertNothingSent();
});

it('strips viewer-private fields and refuses an unbounded cross-scope endpoint', function (): void {
    securityDns([]);
    Http::fake(['https://hooks.test/*' => Http::response('', 200)]);

    $endpoint = securityEndpoint([
        'data_allowlist' => ['message_id', 'viewer', 'unread_count'],
    ]);
    $delivery = securityDelivery($endpoint);
    securityDeliver($delivery);

    Http::assertSent(function ($request): bool {
        $body = $request->body();

        return str_contains($body, 'message_id')
            && ! str_contains($body, 'viewer')
            && ! str_contains($body, 'unread_count')
            && ! str_contains($body, 'topsecret');
    });

    expect($delivery->refresh()->last_error)->toBeNull()
        ->and($delivery->failure_class)->toBeNull();

    $foreign = securityEndpoint([
        'url' => 'https://hooks.test/foreign',
        'storage_connection' => 'other',
        'allow_cross_scope' => true,
        'delivery_scope' => 'storage',
    ]);

    expect(app(DeliveryGate::class)->scopeAllows($foreign))->toBeFalse();
});

## packages/webhooks/tests/Unit/EgressProfileTest.php
<?php

declare(strict_types=1);

use Chatom\Configuration\Exceptions\InvalidConfigurationException;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Webhooks\Contracts\Internal\DnsResolver;
use Chatom\Webhooks\Internal\Services\WebhookEgress;
use Chatom\Webhooks\Internal\Settings\EgressProfile;
use Chatom\Webhooks\Internal\Settings\EgressProfiles;

function profileEgress(array $addresses): WebhookEgress
{
    return new WebhookEgress(new class($addresses) implements DnsResolver
    {
        public function __construct(private array $addresses) {}

        public function resolve(string $host): array
        {
            return $this->addresses;
        }
    });
}

it('requires both a profile CIDR and its optional host allowlist for private egress', function (): void {
    $profile = new EgressProfile('corp', ['10.20.0.0/16'], ['hooks.internal']);

    expect(profileEgress(['10.20.1.5'])->inspect('https://hooks.internal/hook', $profile)->allowed)->toBeTrue()
        ->and(profileEgress(['10.21.0.1'])->inspect('https://hooks.internal/hook', $profile)->reason)->toBe('address_denied')
        ->and(profileEgress(['10.20.1.5'])->inspect('https://other.internal/hook', $profile)->allowed)->toBeFalse()
        ->and(profileEgress(['10.20.1.5'])->inspect('https://hooks.internal/hook', EgressProfile::public())->allowed)->toBeFalse()
        ->and(profileEgress(['93.184.216.34'])->inspect('https://other.test/hook', $profile)->allowed)->toBeTrue();
});

it('always denies metadata and reserved addresses even under an adversarial broad profile', function (string $ip): void {
    $profile = new EgressProfile('adversarial', ['0.0.0.0/0', '::/0'], []);
    $literal = str_contains($ip, ':') ? '['.$ip.']' : $ip;

    expect(profileEgress([$ip])->inspect('https://hooks.test/hook', $profile)->reason)->toBe('address_denied')
        ->and(profileEgress([])->inspect('https://'.$literal.'/hook', $profile)->reason)->toBe('address_denied');
})->with([
    '169.254.169.254', 'fd00:ec2::254', 'fd00:ec2::23', '100.100.100.200',
    '168.63.129.16', 'fd20:ce::254', '192.0.0.192', '::ffff:169.254.169.254',
    '::ffff:a9fe:a9fe', '0:0:0:0:0:ffff:a9fe:a9fe', '::169.254.169.254',
    '127.0.0.1', '::1', '0.0.0.0', '::', 'fe80::1', '224.0.0.1', 'ff02::1', '192.0.2.1',
]);

it('always denies metadata hostnames even when DNS returns a public address', function (string $host): void {
    expect(profileEgress(['93.184.216.34'])->inspect('https://'.$host.'/hook', new EgressProfile('corp', ['10.20.0.0/16'], []))->reason)
        ->toBe('address_denied');
})->with(['metadata.google.internal', 'METADATA.GOOGLE.INTERNAL', 'metadata.goog', 'metadata.tencentyun.com', 'instance-data', 'instance-data.ec2.internal']);

it('normalizes mapped and compatible IPv6 before profile matching and formats IPv6 URLs', function (): void {
    $corp = new EgressProfile('corp', ['10.20.0.0/16', 'fd12:3456::/48'], []);
    expect(profileEgress([])->inspect('https://[::ffff:a14:105]/hook', $corp)->allowed)->toBeTrue()
        ->and(profileEgress([])->inspect('https://[::a14:105]/hook', $corp)->allowed)->toBeTrue()
        ->and(profileEgress([])->inspect('https://[fd12:3456::5]/hook', $corp)->url)->toBe('https://[fd12:3456::5]/hook');
});

it('rejects invalid or unsafe profile configuration during compilation', function (string $name, array $definition): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', [$name => $definition]);
    expect(fn () => app(EgressProfiles::class))->toThrow(InvalidConfigurationException::class);
})->with([
    ['public', []], ['Bad Name', []], ['corp', ['allowed_private_cidrs' => ['invalid']]],
    ['corp', ['allowed_private_cidrs' => ['10.0.0.0/33']]], ['corp', ['allowed_hosts' => ['*.internal']]],
    ['corp', ['allowed_hosts' => ['metadata.google.internal']]],
    ...array_map(fn (string $cidr): array => ['corp', ['allowed_private_cidrs' => [$cidr]]], [
        '0.0.0.0/0', '169.254.0.0/16', 'fd00::/8', '100.100.100.0/24', '168.63.129.16/32',
        'fd20:ce::254/128', '192.0.0.192/32', '::ffff:169.254.169.254/128', '::/0', 'fe80::/10',
    ]),
]);

it('compiles a named private profile and keeps public implicit', function (): void {
    ChatomConfig::set('chatom-webhooks.egress.profiles', ['corp' => [
        'allowed_private_cidrs' => ['10.20.0.0/16', 'fd12:3456::/48'], 'allowed_hosts' => ['HOOKS.INTERNAL'],
    ]]);
    $policy = app(EgressProfiles::class);
    expect($policy->profile('corp')->hosts)->toBe(['hooks.internal'])
        ->and($policy->profile(null)->name)->toBe('public')
        ->and($policy->profile('missing'))->toBeNull();
});

it('denies metadata returned by the second DNS resolution under a broad profile', function (): void {
    $dns = new class implements DnsResolver
    {
        private int $calls = 0;

        public function resolve(string $host): array
        {
            return ++$this->calls === 1 ? ['93.184.216.34'] : ['168.63.129.16'];
        }
    };
    expect((new WebhookEgress($dns))->inspect('https://hooks.test/hook', new EgressProfile('adversarial', ['0.0.0.0/0'], []))->reason)
        ->toBe('address_denied');
});

## Remaining product diff
diff --git a/UPGRADING.md b/UPGRADING.md
index 98265dd3..63921d65 100644
--- a/UPGRADING.md
+++ b/UPGRADING.md
@@ -1,12 +1,28 @@
 # Upgrading
 
+## Webhook private egress profiles (1.0 RC)
+
+The V2 webhook schema step adds nullable `egress_profile` and drops
+`allow_private_network`. Existing private-network grants are discarded: every endpoint
+becomes public-only until a configured profile is assigned. V1 steps remain unchanged.
+Run `chatom:schema:sync` and forward migrations for every space after updating.
+Rollback restores a false boolean on every endpoint; it does not restore prior grants.
+
+Define `chatom-webhooks.egress.profiles` with explicit private CIDRs and optional exact
+hosts, retain `trusted_global` plus a finite scope allowlist on the endpoint, then run
+`php artisan chatom:webhooks:egress-profile ENDPOINT_ID PROFILE --space=default`.
+Use `--clear` to return to public-only. Each assignment is audited and increments the
+destination revision, suppressing deliveries queued under the old revision. The removed
+`allowPrivateNetwork` argument and `allow_private_network` update key no longer grant
+private egress. See [Private egress profiles](docs/realtime/webhooks.md#private-egress-profiles).
+
 ## 1.0 schema baseline V1 (from any 0.x install)
 
 The 1.0 line replaces every earlier migration with the schema baseline V1. There is
 no in-place upgrade from `0.1.0` or `0.5.0` databases.
 
 1. Install 1.0 into a new database. The previous migration files are gone: core ships
-   ten default-space files, attachments one, webhooks two and poll two, all named
+   ten default-space files, attachments one, webhooks three and poll two, all named
    `2026_10_01_*_chatom_default_*`. Forum and every non-default space get their thin
    migrations from `php artisan chatom:schema:sync`.
 2. Run `php artisan chatom:install` (or `chatom:schema:sync` followed by `migrate`).
diff --git a/docs/realtime/webhooks.md b/docs/realtime/webhooks.md
index 58358da4..8b3850b8 100644
--- a/docs/realtime/webhooks.md
+++ b/docs/realtime/webhooks.md
@@ -31,3 +31,47 @@ Keep endpoint URLs and signing keys private. Configure endpoint subscriptions an
 ## Operations
 
 Use `php artisan chatom:doctor --format=json` for read-only backlog and worker diagnostics. `php artisan chatom:prune` removes legacy dispatched outbox and terminal delivery rows after the configured retention window while preserving pending work and idempotency receipts. [Diagnosis](/guide/diagnosis) explains the codes, and [Recovery](/guide/recovery) covers repair, redrive and restore rehearsal.
+
+## Private egress profiles
+
+Endpoints use the implicit `public` profile by default (`egress_profile = null`).
+Private destinations need a named profile in `config/chatom-webhooks.php`:
+
+```php
+'egress' => [
+    'profiles' => [
+        'corp' => [
+            'allowed_private_cidrs' => ['10.20.0.0/16'],
+            'allowed_hosts' => ['hooks.internal'],
+        ],
+    ],
+],
+```
+
+A profile name must match `^[a-z0-9][a-z0-9_-]{0,63}$`; `public` is reserved.
+A private address must belong to a profile CIDR and, when `allowed_hosts` is nonempty,
+its destination host must match an entry exactly. Public destinations remain allowed.
+Wildcards, invalid CIDRs, and CIDRs overlapping the always-denied set fail configuration
+compilation. Loopback, link-local, multicast, reserved addresses and cloud metadata
+addresses and hostnames are always denied, including IPv4 embedded in IPv6, repeated
+DNS resolution and each redirect hop. DNS answers are pinned for the HTTP request.
+
+Only an endpoint with `trusted_global` delivery scope and a finite scope allowlist
+may use a private profile. An operator assigns or clears it with:
+
+```bash
+php artisan chatom:webhooks:egress-profile ENDPOINT_ID corp --space=default
+php artisan chatom:webhooks:egress-profile ENDPOINT_ID --clear --space=default
+```
+
+Assignments increment the destination revision and record `egress_profile_changed`
+with the endpoint, previous and next profiles, and actor `system:cli`. Pending deliveries
+of the old revision are suppressed. Removing a profile from config suppresses endpoints
+still referring to it as `egress_profile_unknown`.
+
+Headless integrations using the internal `EndpointAudience::assignEgressProfile` operation
+must define Laravel Gate ability `chatom.webhooks.manage-egress` (endpoint and proposed
+profile arguments); an undefined or denied ability makes no endpoint or audit write.
+Ordinary endpoint create/update cannot assign a private profile. No public endpoint
+management API is provided. `chatom:doctor` reports `DOC-EGRESS-001` if a configured host
+does not resolve, resolves outside its profile CIDRs, or resolves to an always-denied address.
diff --git a/docs/reference/commands.md b/docs/reference/commands.md
index cad811b0..a66d221d 100644
--- a/docs/reference/commands.md
+++ b/docs/reference/commands.md
@@ -15,6 +15,22 @@ After adding a space or a chatom package run both commands, in this order:
 php artisan chatom:schema:sync && php artisan migrate
 ```
 
+## `chatom:webhooks:egress-profile`
+
+Installed by `axiomasoft/chatom-webhooks`:
+
+```sh
+chatom:webhooks:egress-profile <endpoint> [profile] [--clear] [--space=default]
+```
+
+Specify a configured egress profile (or `public`), or use `--clear` to restore the
+implicit public profile. The endpoint is resolved in the selected space. A private
+profile requires `trusted_global` scope with a finite allowlist. Unknown profiles,
+missing endpoints and conflicting arguments exit `1` without an assignment. A
+successful assignment increments its destination revision and writes an audit record
+with actor `system:cli`; the command's shell access provides operator authority.
+See [Private egress profiles](/realtime/webhooks#private-egress-profiles).
+
 ## `chatom:schema:sync`
 
 ```
diff --git a/docs/reference/config-schema.md b/docs/reference/config-schema.md
index 68b7707e..9c2a99ec 100644
--- a/docs/reference/config-schema.md
+++ b/docs/reference/config-schema.md
@@ -133,6 +133,7 @@ The tables below are generated by `scripts/generate-config-schema.php` from regi
 | --- | --- | --- | --- | --- |
 | `chatom-webhooks.backoff` | `list<int>` | `[10,30,60,300]` | 1..86400 | Retry delays in seconds by failed attempt; the last entry repeats. |
 | `chatom-webhooks.disable_after_failures` | `int` | `10` | 1..1000 | Consecutive endpoint failures that deactivate the endpoint. |
+| `chatom-webhooks.egress.profiles` | `map` | `[]` |  | Named operator-managed private egress profiles; public is implicit and reserved. |
 | `chatom-webhooks.enabled` | `bool` | `true` |  | Fan outbox events out to webhook endpoints. |
 | `chatom-webhooks.lease_seconds` | `int` | `40` | 2..3600 | Seconds a worker holds a delivery lease; must exceed timeout. |
 | `chatom-webhooks.max_attempts` | `int` | `5` | 1..100 | Delivery attempts before a delivery is marked dead. |
diff --git a/docs/reference/data-model.md b/docs/reference/data-model.md
index d0607b2a..e7767277 100644
--- a/docs/reference/data-model.md
+++ b/docs/reference/data-model.md
@@ -378,12 +378,12 @@ Primary key: `id`.
 | `delivery_scope` | string(24) | no | `storage` |
 | `scope_allowlist` | json | yes | — |
 | `allow_cross_scope` | boolean | no | `false` |
-| `allow_private_network` | boolean | no | `false` |
 | `revoked_at` | dateTime | yes | — |
 | `last_triggered_at` | dateTime | yes | — |
 | `failure_count` | bigInteger unsigned | no | `0` |
 | `created_at` | dateTime | yes | — |
 | `updated_at` | dateTime | yes | — |
+| `egress_profile` | string(64) | yes | — |
 
 Primary key: `id`.
 
diff --git a/docs/reference/public-api.md b/docs/reference/public-api.md
index e5df3a70..9c4f1aee 100644
--- a/docs/reference/public-api.md
+++ b/docs/reference/public-api.md
@@ -4826,7 +4826,7 @@ Implements `Chatom\Plugins\Contracts\Plugin`.
 
 Constants:
 
-- `const CONFIG_SECTIONS = ['Chatom\Webhooks\Internal\Sections\WebhooksSection', 'Chatom\Webhooks\Internal\Sections\WebhookStorageSection']`
+- `const CONFIG_SECTIONS = ['Chatom\Webhooks\Internal\Sections\WebhooksSection', 'Chatom\Webhooks\Internal\Sections\WebhookStorageSection', 'Chatom\Webhooks\Internal\Sections\EgressProfilesSection']`
 - `const ID = 'chatom.webhooks'`
 
 Methods:
@@ -4842,7 +4842,7 @@ Extends `Illuminate\Support\ServiceProvider`.
 
 Constants:
 
-- `const CONFIG_SECTIONS = ['Chatom\Webhooks\Internal\Sections\WebhooksSection', 'Chatom\Webhooks\Internal\Sections\WebhookStorageSection']`
+- `const CONFIG_SECTIONS = ['Chatom\Webhooks\Internal\Sections\WebhooksSection', 'Chatom\Webhooks\Internal\Sections\WebhookStorageSection', 'Chatom\Webhooks\Internal\Sections\EgressProfilesSection']`
 
 Methods:
 
diff --git a/packages/core/src/Audit/Internal/DatabaseAuditRecorder.php b/packages/core/src/Audit/Internal/DatabaseAuditRecorder.php
index 78fa5b52..728ea665 100644
--- a/packages/core/src/Audit/Internal/DatabaseAuditRecorder.php
+++ b/packages/core/src/Audit/Internal/DatabaseAuditRecorder.php
@@ -40,6 +40,8 @@ final readonly class DatabaseAuditRecorder implements AuditRecorder
         'event_id',
         'destination_revision',
         'count',
+        'from',
+        'to',
     ];
 
     public function __construct(
@@ -82,7 +84,7 @@ final readonly class DatabaseAuditRecorder implements AuditRecorder
 
     /**
      * @param  array<string, mixed>  $target
-     * @return array<string, string>
+     * @return array<string, string|null>
      */
     public static function target(array $target): array
     {
@@ -93,6 +95,12 @@ final readonly class DatabaseAuditRecorder implements AuditRecorder
                 continue;
             }
 
+            if ($value === null && in_array($key, ['from', 'to'], true)) {
+                $clean[$key] = null;
+
+                continue;
+            }
+
             if (! is_scalar($value) || $value === '') {
                 continue;
             }
@@ -106,7 +114,7 @@ final readonly class DatabaseAuditRecorder implements AuditRecorder
         $out = [];
 
         foreach ($redacted as $key => $value) {
-            if (is_string($value) && $value !== '[redacted]') {
+            if ((is_string($value) && $value !== '[redacted]') || ($value === null && in_array($key, ['from', 'to'], true))) {
                 $out[(string) $key] = $value;
             }
         }
diff --git a/packages/webhooks/config/chatom-webhooks.php b/packages/webhooks/config/chatom-webhooks.php
index d9a62c1e..091498e9 100644
--- a/packages/webhooks/config/chatom-webhooks.php
+++ b/packages/webhooks/config/chatom-webhooks.php
@@ -4,6 +4,9 @@ declare(strict_types=1);
 
 return [
     'enabled' => true,
+    'egress' => [
+        'profiles' => [],
+    ],
     // Replace only the models you extend; unlisted entities keep the built-in models.
     'models' => [],
     'timeout' => env('CHATOM_WEBHOOK_TIMEOUT', 10),
diff --git a/packages/webhooks/resources/contracts/config-schema.json b/packages/webhooks/resources/contracts/config-schema.json
index 6efa797c..29749958 100644
--- a/packages/webhooks/resources/contracts/config-schema.json
+++ b/packages/webhooks/resources/contracts/config-schema.json
@@ -25,6 +25,12 @@
             "min": 1,
             "max": 1000
         },
+        {
+            "path": "chatom-webhooks.egress.profiles",
+            "type": "map",
+            "default": [],
+            "doc": "Named operator-managed private egress profiles; public is implicit and reserved."
+        },
         {
             "path": "chatom-webhooks.enabled",
             "type": "bool",
diff --git a/packages/webhooks/resources/contracts/php-api.json b/packages/webhooks/resources/contracts/php-api.json
index eecb801d..e2996a19 100644
--- a/packages/webhooks/resources/contracts/php-api.json
+++ b/packages/webhooks/resources/contracts/php-api.json
@@ -14,7 +14,7 @@
                 "Chatom\\Plugins\\Contracts\\Plugin"
             ],
             "constants": {
-                "CONFIG_SECTIONS": "['Chatom\\Webhooks\\Internal\\Sections\\WebhooksSection', 'Chatom\\Webhooks\\Internal\\Sections\\WebhookStorageSection']",
+                "CONFIG_SECTIONS": "['Chatom\\Webhooks\\Internal\\Sections\\WebhooksSection', 'Chatom\\Webhooks\\Internal\\Sections\\WebhookStorageSection', 'Chatom\\Webhooks\\Internal\\Sections\\EgressProfilesSection']",
                 "ID": "'chatom.webhooks'"
             },
             "methods": {
@@ -32,7 +32,7 @@
             ],
             "extends": "Illuminate\\Support\\ServiceProvider",
             "constants": {
-                "CONFIG_SECTIONS": "['Chatom\\Webhooks\\Internal\\Sections\\WebhooksSection', 'Chatom\\Webhooks\\Internal\\Sections\\WebhookStorageSection']"
+                "CONFIG_SECTIONS": "['Chatom\\Webhooks\\Internal\\Sections\\WebhooksSection', 'Chatom\\Webhooks\\Internal\\Sections\\WebhookStorageSection', 'Chatom\\Webhooks\\Internal\\Sections\\EgressProfilesSection']"
             },
             "methods": {
                 "boot": "boot(): void",
@@ -53,6 +53,7 @@
                 300
             ],
             "chatom-webhooks.disable_after_failures": 10,
+            "chatom-webhooks.egress.profiles": [],
             "chatom-webhooks.enabled": true,
             "chatom-webhooks.lease_seconds": 40,
             "chatom-webhooks.max_attempts": 5,
@@ -72,6 +73,10 @@
             {
                 "name": "chatom:relay",
                 "signature": "chatom:relay [options]"
+            },
+            {
+                "name": "chatom:webhooks:egress-profile",
+                "signature": "chatom:webhooks:egress-profile [options] [--] <endpoint> [<profile>]"
             }
         ],
         "publishTags": [
diff --git a/packages/webhooks/src/Enums/Internal/SuppressionReason.php b/packages/webhooks/src/Enums/Internal/SuppressionReason.php
index 9f4230a3..d4b2d0ca 100644
--- a/packages/webhooks/src/Enums/Internal/SuppressionReason.php
+++ b/packages/webhooks/src/Enums/Internal/SuppressionReason.php
@@ -20,6 +20,7 @@ enum SuppressionReason: string
     case UrlAmbiguous = 'url_ambiguous';
     case PortDenied = 'port_denied';
     case DnsFailed = 'dns_failed';
+    case EgressProfileUnknown = 'egress_profile_unknown';
     case AddressDenied = 'address_denied';
     case RebindingDenied = 'rebinding_denied';
     case RedirectDenied = 'redirect_denied';
diff --git a/packages/webhooks/src/Internal/Jobs/DeliverWebhook.php b/packages/webhooks/src/Internal/Jobs/DeliverWebhook.php
index 2d35d293..8aa0ed1d 100644
--- a/packages/webhooks/src/Internal/Jobs/DeliverWebhook.php
+++ b/packages/webhooks/src/Internal/Jobs/DeliverWebhook.php
@@ -13,7 +13,6 @@ use Chatom\Webhooks\Internal\Services\EgressDecision;
 use Chatom\Webhooks\Internal\Services\PayloadAudience;
 use Chatom\Webhooks\Internal\Services\WebhookDeliveryAttempt;
 use Chatom\Webhooks\Internal\Services\WebhookDispatcher;
-use Chatom\Webhooks\Internal\Services\WebhookEgress;
 use Chatom\Webhooks\Internal\Services\WebhookSignature;
 use Chatom\Webhooks\Internal\Services\WebhookStorage;
 use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
@@ -218,12 +217,7 @@ final class DeliverWebhook implements ShouldQueue
             }
 
             $next = $this->absoluteUrl(current: $url, location: $location);
-            $trusted = (bool) $endpoint->allow_private_network
-                && (string) $endpoint->delivery_scope === 'trusted_global';
-            $hop = app(WebhookEgress::class)->inspect(
-                url: $next,
-                allowPrivate: $trusted && $gate->scopeAllows($endpoint),
-            );
+            $hop = $gate->egress(endpoint: $endpoint, url: $next);
 
             if (! $hop->allowed || $hop->url === null) {
                 return EgressDecision::deny($hop->reason ?? 'redirect_denied');
@@ -263,7 +257,10 @@ final class DeliverWebhook implements ShouldQueue
             ->withOptions([
                 'allow_redirects' => false,
                 'curl' => [
-                    CURLOPT_RESOLVE => ["{$host}:{$port}:{$pin}"],
+                    CURLOPT_RESOLVE => [
+                        (str_contains($host, ':') ? '['.$host.']' : $host).':'.$port.':'
+                            .(str_contains($pin, ':') ? '['.$pin.']' : $pin),
+                    ],
                 ],
             ])
             ->withHeaders([
diff --git a/packages/webhooks/src/Internal/Schema/WebhooksSchemaComponent.php b/packages/webhooks/src/Internal/Schema/WebhooksSchemaComponent.php
index de4facc9..46eb9942 100644
--- a/packages/webhooks/src/Internal/Schema/WebhooksSchemaComponent.php
+++ b/packages/webhooks/src/Internal/Schema/WebhooksSchemaComponent.php
@@ -7,6 +7,7 @@ namespace Chatom\Webhooks\Internal\Schema;
 use Chatom\Schema\Contracts\SchemaComponent;
 use Chatom\Schema\Data\SchemaSpace;
 use Chatom\Webhooks\Internal\Schema\Steps\V1;
+use Chatom\Webhooks\Internal\Schema\Steps\V2;
 
 /** Webhook endpoints and deliveries of every space, next to the space outbox they fan out from. */
 final class WebhooksSchemaComponent implements SchemaComponent
@@ -26,6 +27,7 @@ final class WebhooksSchemaComponent implements SchemaComponent
         return [
             '2026_10_01_000201_create_webhook_endpoints' => V1\CreateWebhookEndpoints::class,
             '2026_10_01_000202_create_webhook_deliveries' => V1\CreateWebhookDeliveries::class,
+            '2026_10_03_000203_replace_private_network_flag' => V2\ReplacePrivateNetworkFlag::class,
         ];
     }
 
diff --git a/packages/webhooks/src/Internal/Sections/WebhooksSection.php b/packages/webhooks/src/Internal/Sections/WebhooksSection.php
index 1d2eb9e1..f011ee26 100644
--- a/packages/webhooks/src/Internal/Sections/WebhooksSection.php
+++ b/packages/webhooks/src/Internal/Sections/WebhooksSection.php
@@ -41,6 +41,7 @@ final class WebhooksSection implements ConfigSection
             rotationWindowSeconds: $config->int('rotation_window_seconds', 86_400, 60, 2_592_000, doc: 'Seconds the previous signing secret stays valid after rotation.'),
             maxRedirects: $config->int('max_redirects', 3, 0, 10, doc: 'HTTP redirects followed per delivery; 0 follows none.'),
             maxBodyBytes: $config->int('max_body_bytes', 262_144, 1024, 16_777_216, doc: 'Largest request body sent; larger deliveries are suppressed as payload_too_large.'),
+
         );
     }
 }
diff --git a/packages/webhooks/src/Internal/Services/DeliveryGate.php b/packages/webhooks/src/Internal/Services/DeliveryGate.php
index 3f97bc72..95d31698 100644
--- a/packages/webhooks/src/Internal/Services/DeliveryGate.php
+++ b/packages/webhooks/src/Internal/Services/DeliveryGate.php
@@ -6,6 +6,7 @@ namespace Chatom\Webhooks\Internal\Services;
 
 use Chatom\Webhooks\Enums\Internal\DeliveryScope;
 use Chatom\Webhooks\Enums\Internal\SuppressionReason;
+use Chatom\Webhooks\Internal\Settings\EgressProfiles;
 use Chatom\Webhooks\Models\Internal\WebhookDelivery;
 use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
 
@@ -17,6 +18,7 @@ final class DeliveryGate
 {
     public function __construct(
         private readonly WebhookEgress $egress,
+        private readonly EgressProfiles $policy,
     ) {}
 
     public function denial(WebhookDelivery $delivery, WebhookEndpoint $endpoint): ?string
@@ -80,12 +82,19 @@ final class DeliveryGate
         return array_values(array_unique($ids));
     }
 
-    public function egress(WebhookEndpoint $endpoint): EgressDecision
+    public function egress(WebhookEndpoint $endpoint, ?string $url = null): EgressDecision
     {
-        $trusted = (string) ($endpoint->delivery_scope ?? '') === DeliveryScope::TrustedGlobal->value
-            && (bool) $endpoint->allow_private_network
-            && $this->finiteAllowlist($endpoint->scope_allowlist) !== [];
+        $profile = $this->policy->profile($endpoint->egress_profile);
 
-        return $this->egress->inspect(url: (string) $endpoint->url, allowPrivate: $trusted);
+        if ($profile === null) {
+            return EgressDecision::deny(SuppressionReason::EgressProfileUnknown->value);
+        }
+
+        if ($profile->name !== 'public' && ((string) $endpoint->delivery_scope !== DeliveryScope::TrustedGlobal->value
+            || $this->finiteAllowlist($endpoint->scope_allowlist) === [])) {
+            return EgressDecision::deny(SuppressionReason::ScopeDenied->value);
+        }
+
+        return $this->egress->inspect(url: $url ?? (string) $endpoint->url, profile: $profile);
     }
 }
diff --git a/packages/webhooks/src/Internal/Services/EndpointAudience.php b/packages/webhooks/src/Internal/Services/EndpointAudience.php
index d1abf5b3..00766329 100644
--- a/packages/webhooks/src/Internal/Services/EndpointAudience.php
+++ b/packages/webhooks/src/Internal/Services/EndpointAudience.php
@@ -11,9 +11,13 @@ use Chatom\Audit\Enums\AuditAction;
 use Chatom\Spaces\Contracts\SpaceDefinitions;
 use Chatom\Spaces\Data\SpaceId;
 use Chatom\Webhooks\Enums\Internal\DeliveryScope;
+use Chatom\Webhooks\Internal\Settings\EgressProfile;
+use Chatom\Webhooks\Internal\Settings\EgressProfiles;
 use Chatom\Webhooks\Internal\Settings\WebhookDeliveryPolicy;
 use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
 use DateTimeImmutable;
+use Illuminate\Auth\Access\AuthorizationException;
+use Illuminate\Support\Facades\Gate;
 use InvalidArgumentException;
 
 /**
@@ -27,6 +31,7 @@ final class EndpointAudience
         private readonly WebhookEgress $egress,
         private readonly AuditRecorder $audits,
         private readonly WebhookDeliveryPolicy $policy,
+        private readonly EgressProfiles $profiles,
     ) {}
 
     /**
@@ -43,16 +48,14 @@ final class EndpointAudience
         ?string $storageConnection = null,
         ?array $dataAllowlist = null,
         ?array $scopeAllowlist = null,
-        bool $allowPrivateNetwork = false,
     ): WebhookEndpoint {
         $this->assertEvents($events);
         $this->assertSecret($secret);
         $allowlist = $this->assertScope(
             scope: $scope,
             scopeAllowlist: $scopeAllowlist,
-            allowPrivateNetwork: $allowPrivateNetwork,
         );
-        $this->assertUrl(url: $url, allowPrivate: $allowPrivateNetwork && $scope === DeliveryScope::TrustedGlobal);
+        $this->assertUrl(url: $url, profile: EgressProfile::public());
 
         $storageSpace = app(SpaceDefinitions::class)->get(SpaceId::from($space ?? 'default'));
 
@@ -69,7 +72,7 @@ final class EndpointAudience
             'delivery_scope' => $scope->value,
             'scope_allowlist' => $allowlist,
             'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
-            'allow_private_network' => $allowPrivateNetwork && $scope === DeliveryScope::TrustedGlobal,
+            'egress_profile' => null,
         ]);
         $this->auditEndpoint($endpoint, 'created');
 
@@ -89,9 +92,6 @@ final class EndpointAudience
         $scopeAllowlist = array_key_exists('scope_allowlist', $changes)
             ? $changes['scope_allowlist']
             : $endpoint->scope_allowlist;
-        $allowPrivate = array_key_exists('allow_private_network', $changes)
-            ? (bool) $changes['allow_private_network']
-            : (bool) $endpoint->allow_private_network;
 
         if (! is_array($events)) {
             throw new InvalidArgumentException('event_allowlist_required');
@@ -102,11 +102,15 @@ final class EndpointAudience
         $allowlist = $this->assertScope(
             scope: $scope,
             scopeAllowlist: is_array($scopeAllowlist) ? $scopeAllowlist : null,
-            allowPrivateNetwork: $allowPrivate,
         );
+
+        if ($this->profile($endpoint->egress_profile)->name !== 'public' && $scope !== DeliveryScope::TrustedGlobal) {
+            throw new InvalidArgumentException('private_egress_requires_trusted_global');
+        }
+
         $this->assertUrl(
             url: $url,
-            allowPrivate: $allowPrivate && $scope === DeliveryScope::TrustedGlobal,
+            profile: $this->profile($endpoint->egress_profile),
         );
 
         $endpoint->forceFill([
@@ -118,7 +122,6 @@ final class EndpointAudience
             'delivery_scope' => $scope->value,
             'scope_allowlist' => $allowlist,
             'allow_cross_scope' => $scope === DeliveryScope::TrustedGlobal,
-            'allow_private_network' => $allowPrivate && $scope === DeliveryScope::TrustedGlobal,
             'storage_connection' => array_key_exists('storage_connection', $changes)
                 ? $changes['storage_connection']
                 : $endpoint->storage_connection,
@@ -132,6 +135,42 @@ final class EndpointAudience
         return $updated;
     }
 
+    public function assignEgressProfile(WebhookEndpoint $endpoint, ?string $profile, ActorRef $by, bool $operator = false): WebhookEndpoint
+    {
+        return $endpoint->getConnection()->transaction(function () use ($endpoint, $profile, $by, $operator): WebhookEndpoint {
+            /** @var WebhookEndpoint $current */
+            $current = $endpoint->newQuery()->lockForUpdate()->findOrFail($endpoint->getKey());
+
+            if (! $operator && ! Gate::allows('chatom.webhooks.manage-egress', [$current, $profile])) {
+                throw new AuthorizationException('egress_profile_assignment_denied');
+            }
+
+            $resolved = $this->profile($profile);
+
+            if ($resolved->name !== 'public' && ((string) $current->delivery_scope !== DeliveryScope::TrustedGlobal->value
+                || $this->gate->finiteAllowlist($current->scope_allowlist) === [])) {
+                throw new InvalidArgumentException('private_egress_requires_trusted_global');
+            }
+
+            $from = $current->egress_profile;
+            $current->forceFill(['egress_profile' => $profile, 'revision' => ((int) $current->revision) + 1])->save();
+            $this->audits->record(new AuditRecord(
+                action: AuditAction::Endpoint,
+                actor: $by,
+                target: ['endpoint_id' => (string) $current->getKey(), 'from' => $from, 'to' => $profile],
+                outcome: 'egress_profile_changed',
+                occurredAt: new DateTimeImmutable,
+            ));
+
+            return $endpoint->refresh();
+        });
+    }
+
+    private function profile(?string $name): EgressProfile
+    {
+        return $this->profiles->profile($name) ?? throw new InvalidArgumentException('egress_profile_unknown');
+    }
+
     public function disable(WebhookEndpoint $endpoint): WebhookEndpoint
     {
         $endpoint->forceFill(['is_active' => false])->save();
@@ -211,13 +250,9 @@ final class EndpointAudience
      * @param  list<string>|null  $scopeAllowlist
      * @return list<string>|null
      */
-    private function assertScope(DeliveryScope $scope, ?array $scopeAllowlist, bool $allowPrivateNetwork): ?array
+    private function assertScope(DeliveryScope $scope, ?array $scopeAllowlist): ?array
     {
         if ($scope !== DeliveryScope::TrustedGlobal) {
-            if ($allowPrivateNetwork) {
-                throw new InvalidArgumentException('private_network_requires_trusted_global');
-            }
-
             return null;
         }
 
@@ -230,9 +265,9 @@ final class EndpointAudience
         return $finite;
     }
 
-    private function assertUrl(string $url, bool $allowPrivate): void
+    private function assertUrl(string $url, EgressProfile $profile): void
     {
-        $decision = $this->egress->inspect(url: $url, allowPrivate: $allowPrivate);
+        $decision = $this->egress->inspect(url: $url, profile: $profile);
 
         if (! $decision->allowed) {
             throw new InvalidArgumentException((string) $decision->reason);
diff --git a/packages/webhooks/src/Internal/Services/WebhookEgress.php b/packages/webhooks/src/Internal/Services/WebhookEgress.php
index 47aeb225..8e8aafab 100644
--- a/packages/webhooks/src/Internal/Services/WebhookEgress.php
+++ b/packages/webhooks/src/Internal/Services/WebhookEgress.php
@@ -6,10 +6,11 @@ namespace Chatom\Webhooks\Internal\Services;
 
 use Chatom\Webhooks\Contracts\Internal\DnsResolver;
 use Chatom\Webhooks\Enums\Internal\SuppressionReason;
+use Chatom\Webhooks\Internal\Settings\EgressProfile;
 
 /**
  * HTTPS egress policy. DNS is injected so checks never open a socket themselves.
- * Every address must be public unless this destination revision is trusted.
+ * Every non-public address needs an explicit profile; metadata is always denied.
  * A second resolution that differs is treated as rebinding.
  */
 final class WebhookEgress
@@ -18,7 +19,7 @@ final class WebhookEgress
         private readonly DnsResolver $dns,
     ) {}
 
-    public function inspect(string $url, bool $allowPrivate): EgressDecision
+    public function inspect(string $url, EgressProfile $profile): EgressDecision
     {
         $parsed = $this->parse($url);
 
@@ -26,13 +27,17 @@ final class WebhookEgress
             return $parsed;
         }
 
-        $first = $this->classify(host: $parsed['host'], allowPrivate: $allowPrivate);
+        if (in_array($parsed['host'], EgressNetwork::ALWAYS_DENY_HOSTS, true)) {
+            return EgressDecision::deny(SuppressionReason::AddressDenied->value);
+        }
+
+        $first = $this->classify(host: $parsed['host'], profile: $profile);
 
         if ($first instanceof EgressDecision) {
             return $first;
         }
 
-        $second = $this->classify(host: $parsed['host'], allowPrivate: $allowPrivate);
+        $second = $this->classify(host: $parsed['host'], profile: $profile);
 
         if ($second instanceof EgressDecision) {
             return $second;
@@ -44,7 +49,8 @@ final class WebhookEgress
 
         $pin = $first[0];
         $port = $parsed['port'];
-        $normalized = 'https://'.$parsed['host'].($port === 443 ? '' : ':'.$port).$parsed['path'];
+        $authority = str_contains($parsed['host'], ':') ? '['.$parsed['host'].']' : $parsed['host'];
+        $normalized = 'https://'.$authority.($port === 443 ? '' : ':'.$port).$parsed['path'];
 
         return EgressDecision::allow(url: $normalized, host: $parsed['host'], port: $port, pin: $pin);
     }
@@ -103,7 +109,7 @@ final class WebhookEgress
     /**
      * @return list<string>|EgressDecision
      */
-    private function classify(string $host, bool $allowPrivate): array|EgressDecision
+    private function classify(string $host, EgressProfile $profile): array|EgressDecision
     {
         $literal = $this->literal($host);
         $addresses = $literal !== null ? [$literal] : $this->dns->resolve($host);
@@ -115,11 +121,11 @@ final class WebhookEgress
         }
 
         foreach ($addresses as $ip) {
-            if (! $allowPrivate && $this->isDeniedAddress($ip)) {
+            if (EgressNetwork::alwaysDenied($ip)) {
                 return EgressDecision::deny(SuppressionReason::AddressDenied->value);
             }
 
-            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
+            if (! EgressNetwork::publicAddress($ip) && ! $this->profileAllows($profile, $host, $ip)) {
                 return EgressDecision::deny(SuppressionReason::AddressDenied->value);
             }
         }
@@ -136,95 +142,18 @@ final class WebhookEgress
         return $host;
     }
 
-    private function isDeniedAddress(string $ip): bool
+    private function profileAllows(EgressProfile $profile, string $host, string $ip): bool
     {
-        $mapped = $this->mappedV4($ip);
-
-        if ($mapped !== null) {
-            $ip = $mapped;
-        }
-
-        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
-            return $this->isDeniedV4($ip) || filter_var(
-                $ip,
-                FILTER_VALIDATE_IP,
-                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
-            ) === false;
-        }
-
-        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
-            return filter_var(
-                $ip,
-                FILTER_VALIDATE_IP,
-                FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
-            ) === false;
+        if ($profile->name === 'public' || ($profile->hosts !== [] && ! in_array($host, $profile->hosts, true))) {
+            return false;
         }
 
-        return true;
-    }
-
-    private function isDeniedV4(string $ip): bool
-    {
-        $packed = inet_pton($ip);
-
-        if ($packed === false) {
-            return true;
-        }
-
-        $ranges = [
-            ['0.0.0.0', 8],
-            ['10.0.0.0', 8],
-            ['100.64.0.0', 10],
-            ['127.0.0.0', 8],
-            ['169.254.0.0', 16],
-            ['172.16.0.0', 12],
-            ['192.0.0.0', 24],
-            ['192.0.2.0', 24],
-            ['192.168.0.0', 16],
-            ['198.18.0.0', 15],
-            ['198.51.100.0', 24],
-            ['203.0.113.0', 24],
-            ['224.0.0.0', 4],
-            ['240.0.0.0', 4],
-        ];
-
-        foreach ($ranges as [$network, $bits]) {
-            $net = inet_pton($network);
-
-            if ($net !== false && $this->samePrefix($packed, $net, $bits)) {
+        foreach ($profile->cidrs as $cidr) {
+            if (EgressNetwork::contains($cidr, $ip)) {
                 return true;
             }
         }
 
         return false;
     }
-
-    private function samePrefix(string $packed, string $network, int $bits): bool
-    {
-        $bytes = intdiv($bits, 8);
-        $rest = $bits % 8;
-
-        if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($network, 0, $bytes)) {
-            return false;
-        }
-
-        if ($rest === 0) {
-            return true;
-        }
-
-        $mask = (0xFF << (8 - $rest)) & 0xFF;
-
-        return (ord($packed[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
-    }
-
-    private function mappedV4(string $ip): ?string
-    {
-        if (! str_starts_with(strtolower($ip), '::ffff:')) {
-            return null;
-        }
-
-        $tail = substr($ip, 7);
-
-        return filter_var($tail, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $tail : null;
-    }
 }
diff --git a/packages/webhooks/src/Models/Internal/WebhookEndpoint.php b/packages/webhooks/src/Models/Internal/WebhookEndpoint.php
index dd52c31d..07ef764e 100644
--- a/packages/webhooks/src/Models/Internal/WebhookEndpoint.php
+++ b/packages/webhooks/src/Models/Internal/WebhookEndpoint.php
@@ -28,7 +28,7 @@ use Illuminate\Support\Carbon;
  * @property int $revision
  * @property string|null $delivery_scope
  * @property bool $allow_cross_scope
- * @property bool $allow_private_network
+ * @property string|null $egress_profile
  * @property Carbon|null $revoked_at
  * @property Carbon|null $previous_secret_expires_at
  * @property Carbon|null $last_triggered_at
@@ -76,7 +76,7 @@ class WebhookEndpoint extends Model
             'previous_signing_secret' => 'encrypted',
             'is_active' => 'boolean',
             'allow_cross_scope' => 'boolean',
-            'allow_private_network' => 'boolean',
+            'egress_profile' => 'string',
             'revision' => 'integer',
             'secret_version' => 'integer',
             'previous_secret_version' => 'integer',
diff --git a/packages/webhooks/src/WebhooksPlugin.php b/packages/webhooks/src/WebhooksPlugin.php
index b4c20fc0..fb0ecb0e 100644
--- a/packages/webhooks/src/WebhooksPlugin.php
+++ b/packages/webhooks/src/WebhooksPlugin.php
@@ -9,11 +9,14 @@ use Chatom\Plugins\Contracts\Plugin;
 use Chatom\Plugins\PluginManifest;
 use Chatom\Plugins\PluginRegistrar;
 use Chatom\Webhooks\Enums\Internal\SuppressionReason;
+use Chatom\Webhooks\Internal\Console\EgressProfileCommand;
 use Chatom\Webhooks\Internal\Console\RedriveCommand;
 use Chatom\Webhooks\Internal\Console\RelayCommand;
 use Chatom\Webhooks\Internal\Schema\WebhooksSchemaComponent;
+use Chatom\Webhooks\Internal\Sections\EgressProfilesSection;
 use Chatom\Webhooks\Internal\Sections\WebhooksSection;
 use Chatom\Webhooks\Internal\Sections\WebhookStorageSection;
+use Chatom\Webhooks\Internal\Services\EgressProfileDoctorSlice;
 use Chatom\Webhooks\Internal\Services\WebhookFanout;
 use Chatom\Webhooks\Legacy\Internal\WebhookBacklogDoctorSlice;
 use Chatom\Webhooks\Legacy\Internal\WebhookDeliveryPruner;
@@ -26,7 +29,7 @@ final class WebhooksPlugin implements Plugin
 {
     public const string ID = 'chatom.webhooks';
 
-    public const array CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class];
+    public const array CONFIG_SECTIONS = [WebhooksSection::class, WebhookStorageSection::class, EgressProfilesSection::class];
 
     public function manifest(): PluginManifest
     {
@@ -45,7 +48,8 @@ final class WebhooksPlugin implements Plugin
             ->pruner(WebhookDeliveryPruner::class)
             ->healthCheck(WebhookBacklogDoctorSlice::class)
             ->healthCheck(WebhookWorkerDoctorSlice::class)
+            ->healthCheck(EgressProfileDoctorSlice::class)
             ->telemetryLabels('failure_class', ...array_column(SuppressionReason::cases(), 'value'))
-            ->commands(RelayCommand::class, RedriveCommand::class);
+            ->commands(RelayCommand::class, RedriveCommand::class, EgressProfileCommand::class);
     }
 }
diff --git a/packages/webhooks/tests/Feature/MigrationReversibilityTest.php b/packages/webhooks/tests/Feature/MigrationReversibilityTest.php
index 21499be4..fb96cfd3 100644
--- a/packages/webhooks/tests/Feature/MigrationReversibilityTest.php
+++ b/packages/webhooks/tests/Feature/MigrationReversibilityTest.php
@@ -4,7 +4,9 @@ declare(strict_types=1);
 
 use Chatom\Schema\Internal\Data\CompiledSchema;
 use Chatom\Schema\Internal\Services\SchemaStepRunner;
+use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
 use Illuminate\Support\Facades\Artisan;
+use Illuminate\Support\Facades\DB;
 use Illuminate\Support\Facades\Schema;
 
 /**
@@ -62,3 +64,23 @@ it('rolls the receipt step back without dropping messages', function (): void {
 
     Artisan::call('migrate:fresh', ['--database' => 'testing']);
 });
+
+it('discards old private grants and never restores them when the egress step rolls back', function (): void {
+    Artisan::call('migrate:fresh', ['--database' => 'testing']);
+    $runner = app(SchemaStepRunner::class);
+    $step = '2026_10_03_000203_replace_private_network_flag';
+    $table = defaultSpaceTable('webhook_endpoints');
+    $endpoint = WebhookEndpoint::query()->create([
+        'space' => 'default', 'url' => 'https://hooks.test/hook', 'events' => ['message.created'],
+        'signing_secret' => 'migration-secret', 'egress_profile' => 'corp',
+    ]);
+
+    $runner->down('default', 'webhooks', $step);
+    expect(Schema::hasColumn($table, 'egress_profile'))->toBeFalse()
+        ->and((bool) DB::table($table)->where('id', $endpoint->getKey())->value('allow_private_network'))->toBeFalse();
+    DB::table($table)->where('id', $endpoint->getKey())->update(['allow_private_network' => true]);
+
+    $runner->up('default', 'webhooks', $step);
+    expect(Schema::hasColumn($table, 'allow_private_network'))->toBeFalse()
+        ->and(DB::table($table)->where('id', $endpoint->getKey())->value('egress_profile'))->toBeNull();
+});
diff --git a/packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php b/packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php
index 2c23aab0..f7e30c35 100644
--- a/packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php
+++ b/packages/webhooks/tests/Feature/WebhookEndpointSecurityTest.php
@@ -2,6 +2,7 @@
 
 declare(strict_types=1);
 
+use Chatom\Actors\Data\ActorRef;
 use Chatom\Configuration\Testing\ChatomConfig;
 use Chatom\Webhooks\Contracts\Internal\DnsResolver;
 use Chatom\Webhooks\Enums\Internal\DeliveryScope;
@@ -177,18 +178,21 @@ it('suppresses a redirect past the configured hop limit', function (): void {
         ->and($delivery->failure_class)->toBe('redirect_limit');
 });
 
-it('allows a trusted-global endpoint onto a private address', function (): void {
+it('allows a trusted-global endpoint onto a private address only after profile assignment', function (): void {
+    ChatomConfig::set('chatom-webhooks.egress.profiles', ['corp' => ['allowed_private_cidrs' => ['10.0.0.0/24'], 'allowed_hosts' => ['hooks.internal']]]);
     securityDns(['hooks.internal' => ['10.0.0.8']]);
     Http::fake(['https://hooks.internal/*' => Http::response('', 200)]);
 
     $endpoint = app(EndpointAudience::class)->create(
-        url: 'https://hooks.internal/receive',
+        url: 'https://hooks.test/receive',
         events: ['message.created'],
         secret: 'topsecret',
         scope: DeliveryScope::TrustedGlobal,
         scopeAllowlist: ['default'],
-        allowPrivateNetwork: true,
     );
+    $audience = app(EndpointAudience::class);
+    $audience->assignEgressProfile($endpoint, 'corp', ActorRef::of('system', 'cli'), operator: true);
+    $audience->update($endpoint, ['url' => 'https://hooks.internal/receive']);
     $delivery = securityDelivery($endpoint);
 
     securityDeliver($delivery);
diff --git a/tests/Golden/schema/pgsql-default.json b/tests/Golden/schema/pgsql-default.json
index 25b1cb7f..91ccc2cd 100644
--- a/tests/Golden/schema/pgsql-default.json
+++ b/tests/Golden/schema/pgsql-default.json
@@ -2303,13 +2303,6 @@
             "is_nullable": "NO",
             "table_name": "chatom_forum_webhook_endpoints"
         },
-        {
-            "column_default": "false",
-            "column_name": "allow_private_network",
-            "data_type": "boolean",
-            "is_nullable": "NO",
-            "table_name": "chatom_forum_webhook_endpoints"
-        },
         {
             "column_default": "",
             "column_name": "created_at",
@@ -2331,6 +2324,13 @@
             "is_nullable": "NO",
             "table_name": "chatom_forum_webhook_endpoints"
         },
+        {
+            "column_default": "",
+            "column_name": "egress_profile",
+            "data_type": "character varying",
+            "is_nullable": "YES",
+            "table_name": "chatom_forum_webhook_endpoints"
+        },
         {
             "column_default": "",
             "column_name": "events",
@@ -3311,13 +3311,6 @@
             "is_nullable": "NO",
             "table_name": "chatom_webhook_endpoints"
         },
-        {
-            "column_default": "false",
-            "column_name": "allow_private_network",
-            "data_type": "boolean",
-            "is_nullable": "NO",
-            "table_name": "chatom_webhook_endpoints"
-        },
         {
             "column_default": "",
             "column_name": "created_at",
@@ -3339,6 +3332,13 @@
             "is_nullable": "NO",
             "table_name": "chatom_webhook_endpoints"
         },
+        {
+            "column_default": "",
+            "column_name": "egress_profile",
+            "data_type": "character varying",
+            "is_nullable": "YES",
+            "table_name": "chatom_webhook_endpoints"
+        },
         {
             "column_default": "",
             "column_name": "events",
@@ -5164,12 +5164,6 @@
             "constraint_type": "CHECK",
             "table_name": "chatom_forum_webhook_endpoints"
         },
-        {
-            "columns": null,
-            "constraint_name": "<not-null>",
-            "constraint_type": "CHECK",
-            "table_name": "chatom_forum_webhook_endpoints"
-        },
         {
             "columns": null,
             "constraint_name": "chatom_forum_webhook_endpoints_delivery_scope_check",
@@ -5902,12 +5896,6 @@
             "constraint_type": "CHECK",
             "table_name": "chatom_webhook_endpoints"
         },
-        {
-            "columns": null,
-            "constraint_name": "<not-null>",
-            "constraint_type": "CHECK",
-            "table_name": "chatom_webhook_endpoints"
-        },
         {
             "columns": null,
             "constraint_name": "chatom_webhook_endpoints_delivery_scope_check",
