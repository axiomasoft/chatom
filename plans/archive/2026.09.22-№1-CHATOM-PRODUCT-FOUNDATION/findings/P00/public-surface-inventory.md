# P00.2 public surface inventory

Observed: `2026-09-22T20:30:43Z`
HEAD: `f87659ffcadb869dc8770ea1045f39c535e3c05c`
Baseline: `findings/P00/repository-baseline.md`, `findings/P00/package-support-matrix.md`

Classification policy is `docs/reference/semver-policy.md`. Nothing below is a runtime receipt. “Check” means a file, test, or CI job was found or was searched and absent. External installs were not queried.

## SemVer classes

| ID | Class | Owner | Declared | Implementation evidence | Check evidence | Consumer evidence | Confidence |
|:--|:--|:--|:--|:--|:--|:--|:--|
| `PS-CONTRACTS` | Contracts `Chatom\Contracts\**` | `php-core` | Full interface is public | 21 PHP files under `packages/core/src/Contracts` | `tests/Arch/ContractsTest.php` asserts the namespace is interfaces. No signature snapshot | Internal companions require `axioma-studio/chatom`. External use unknown | source only |
| `PS-FACADE` | Facade `Chatom\Facades\Chatom` | `php-core` | Every `@method` proxy | `packages/core/src/Facades/Chatom.php` proxies channels, messages, reactions, readReceipts, typing, presence, panel, panels, registerPanel | No `@api` markers in `packages/**/*.php` (`rg` empty). Snapshot test absent | Docs and companions. External use unknown | source only |
| `PS-SERVICES` | Facade-backed services | `php-core` | Policy names `ChannelService`, `MessageService`, `ReactionService`, `PinService`, `ReadReceiptService` and only `@api` methods | Those classes exist, plus `TypingService` and `PresenceService` which the facade proxies and the policy list omits. `PinService` exists and is not a facade `@method` | No `@api` marker found | See `PD-FACADE-LIST` | source only |
| `PS-CORE-CLASSES` | Named extension classes | `php-core` | Policy names `PanelRegistry`, `ChatomDocument`, `MessageResource`, `SenderAuthorization`, `MessageExtensionResolver`, `ViewerProjection`, `Support\Config` | Classes are present under `packages/core/src` | No machine list of “listed methods” beyond docs | Internal | source only |
| `PS-EVENTS` | `Chatom\Events\**` | `php-core` | FQCN, interfaces, public properties | 19 event classes under `packages/core/src/Events` | No golden snapshot | Broadcast subscriber `BroadcastDomainEvents` | source only |
| `PS-EVENT-KEYS` | Event registry keys | `php-core` | Keys with an emission point and a test | `WebhookEvent` enum and webhook services exist | No registry snapshot file | Internal outbox | source only |
| `PS-ENVELOPE` | Event envelope | `php-core` | `event`, `event_id`, `version`, `occurred_at`, `panel`, `actor_id`, `origin`, `data`, `broadcastAs()` | Described in SemVer policy. Not re-derived field-by-field here | No envelope snapshot | Wire consumers unknown | source only |
| `PS-CONFIG` | Config keys, defaults, env, panel overrides | `php-core` | Keys with a read point and a test | `packages/core/config/chatom.php` (423 lines), publish tag `chatom-config` | No config-surface snapshot | Published file is the consumer edit point. External publishes unknown | source only |
| `PS-ROUTES-CORE` | REST routes | `php-core` | Relative path and route name | `packages/core/routes/api.php`, 29 named routes | CI runs Pest, which may hit HTTP tests. This item did not run them | Internal tests only if present; not executed | source only |
| `PS-ROUTES-FORUM` | REST routes | `php-forum` | Same | `packages/forum/routes/api.php`, 19 named routes | Same | Same | source only |
| `PS-ROUTES-POLL` | REST routes | `php-poll` | Same class | `git ls-files packages/poll/routes` empty | Search evidence: no route file | PHP extension, not an HTTP package in this tree | none |
| `PS-ROUTES-VOICE` | REST routes | `php-voice` | Same class | `git ls-files packages/voice/routes` empty | Search evidence: no route file | PHP extension, not an HTTP package in this tree | none |
| `PS-CURSOR` | Response envelope and cursor | `php-core` | `data` / `meta`, end-of-list, `limit` | Documented in SemVer policy. Resources exist (`MessageResource` and others) | No envelope snapshot | Unknown external | source only |
| `PS-ERRORS` | Error codes | `php-core` | Registry of codes and HTTP status | `ChatomServiceProvider` renders a snake_case code from the exception base name. Distinct codes are mentioned on `ActionNotAllowedException` | No error-registry snapshot | Unknown external | source only |
| `PS-MIGRATIONS` | Published migrations and tables | `php-core`, companions | Table names and observable columns | core 11, forum 9, poll 2 migration files. voice 0 | Publish tag `chatom-migrations` copies core migrations. Not applied in this item | Consumer schemas unknown | source only |
| `PS-STUBS` | Generator stubs | `php-core` | Filename and generated contract | 8 files under `packages/core/stubs/{extension,panel}` | Commands `chatom:make-panel` and `chatom:make-extension` register the generators. Not run | Consumer apps unknown | source only |
| `PS-PUBLISH` | Publish tags | `php-core` | Tag name and target path | `chatom-config` → config path; `chatom-migrations` → database/migrations | Declared in `ChatomServiceProvider::boot`. Not executed | Unknown | source only |
| `PS-COMMANDS` | Artisan commands | `php-core`, `php-forum` | Name, required args, options | `chatom:install`, `chatom:make-extension`, `chatom:make-panel`, `chatom:panel:migrations`, `chatom:prune`, `chatom:relay`, `chatom:forum:rerank` | Registered from service providers. Not executed | Unknown | source only |
| `PS-ENUMS` | Enums and openness | `php-core`, `php-forum` | Policy table names closed and extensible cases | Core has 7 enum files under `packages/core/src/Enums`. Forum ranking/search/subscription/taxonomy enums are named in the policy and exist in forum source | `ContractsTest` only checks the `Chatom\Enums` namespace. Openness is not machine-checked | Unknown | source only |
| `PS-EXTENSIONS` | Driver axes and pipeline positions | `php-core` | Mechanism, hookup, unknown-value behaviour, anchor | `docs/architecture/core-boundary.md` names five driver axes and nine send pipes. Null drivers exist for broadcast, push, search, storage, and attachment probe | Arch tests do not assert pipe order | Forum/poll/voice are the in-repo companions | source only |
| `PS-EXCEPTIONS` | `Chatom\Exceptions\**` | `php-core` | FQCN and parent | `ChatomException`, `ActionNotAllowedException`, `NotAMemberException`, `RateLimitExceededException` | Arch test: domain exceptions extend the base | Unknown external catch sites | source only |
| `PS-MIDDLEWARE` | `chatom.user` / `ResolveChatomUser` | `php-core` | Alias and actor resolution | Alias registered in `ChatomServiceProvider` | No snapshot section | HTTP stack | source only |
| `PS-DTOS` | Public DTOs | `php-core` | Properties in public signatures | Policy names `SendMessageData`, `PushNotificationData`, `Panel`, `ChannelTypeDefinition`, `ExtensionTypeDefinition` | No DTO snapshot | Unknown | source only |
| `PS-MODELS` | Eloquent models and map keys | `php-core` | Model FQCN and `chatom.models` / `chatom.table_names` | `git ls-files 'packages/core/src/Models/*.php'` returned 13 paths | No map snapshot | Panel stubs generate consumer models | source only |
| `PS-IDENTITY` | Package identity | all four PHP libraries | Composer name, namespace, provider FQCN, PHP/Laravel floor | See P00.1 matrix. Providers: `ChatomServiceProvider`, `ForumServiceProvider`, `PollServiceProvider`, `VoiceServiceProvider`. Declared PHP `^8.2`, illuminate `^11\|^12\|^13` | Lock resolves framework 13 / Pest 4 on PHP `^8.3`. Floor not changed here | Path repo only. External require unknown | source only |
| `PS-TEST-SURFACE` | Null/fake test doubles | `php-core`, `php-voice` | FQCN and no-infrastructure behaviour | `NullBroadcastDriver`, `NullPushDriver`, `NullSearchDriver`, `NullStorageDriver`, `NullAttachmentProbe`, `FakeAttachmentProbe` | Present as source. Not executed | Test suite | source only |
| `PS-DEPRECATION` | Deprecation window | repo | `@deprecated`, `UPGRADING.md`, REST headers, parallel event keys | `UPGRADING.md` is absent at the repository root. `CHANGELOG.md` exists | Search: `ls UPGRADING.md` fails | n/a | none for a live deprecation window |
| `PS-SNAPSHOT` | Mechanical snapshot of the classes above | repo | `docs/reference/api-snapshot.md` says CI compares `tests/Arch/__snapshots__/api-surface.snapshot.php` via a snapshot test, regenerated by `composer test:api-snapshot:update` | Golden file is not tracked. `composer.json` scripts have no `test:api-snapshot:update`. CI jobs do not mention `CHATOM_UPDATE_API_SNAPSHOT` | Search of `git ls-files` and `composer.json`. N06 disposition: the document describes a gate that is not in the tree | The doc is the only carrier | check-missing |

## Publishable package entrypoints

Private `php-root`, `js-root`, and `js-playground` are excluded. External consumers are unknown for every row.

| ID | Package | Entrypoint | In-repo consumer | External consumer |
|:--|:--|:--|:--|:--|
| `EP-php-core` | `axioma-studio/chatom` | `Chatom\ChatomServiceProvider` | forum, poll, voice, monorepo path repo | unknown |
| `EP-php-forum` | `chatom/forum` | `Chatom\Forum\ForumServiceProvider` | monorepo path repo; `@chatom/forum` is a separate TS package | unknown |
| `EP-php-poll` | `chatom/poll` | `Chatom\Poll\PollServiceProvider` | monorepo path repo | unknown |
| `EP-php-voice` | `chatom/voice` | `Chatom\Voice\VoiceServiceProvider` | monorepo path repo | unknown |
| `EP-js-client` | `@chatom/client` | `clients/client/src/index.ts` exports `ChatomClient` and `createChatomClient` | vue, poll, voice, forum, react, widget, playground | unknown |
| `EP-js-vue` | `@chatom/vue` | `clients/vue/src/index.ts` | poll, voice, forum, widget, playground | unknown |
| `EP-js-poll` | `@chatom/poll` | `clients/poll/src/index.ts` | forum, playground | unknown |
| `EP-js-voice` | `@chatom/voice` | `clients/voice/src/index.ts` | playground | unknown |
| `EP-js-forum` | `@chatom/forum` | `clients/forum/src/index.ts` | playground | unknown |
| `EP-js-react` | `@chatom/react` | `clients/react/src/index.ts` | no other workspace dependency in P00.1 | unknown |
| `EP-js-widget` | `@chatom/widget` | `clients/widget/src/index.ts`; package exports point at `dist/`, which is a build product | no other workspace depends on it | unknown |

## Archived API-freeze decisions

Source: `plans/archive/2026.07.26-CHATOM-API-FREEZE/brief/01-refinements.md`. These are historical owner answers, not a current release contract.

| ID | Decision | Disposition |
|:--|:--|:--|
| `FZ-Q1` | Freeze scope is all four PHP packages. `clients/*` is a separate track. Wire format still binds a future SDK | Current tree matches the package split. TS packages exist and were not frozen by that decision. Wire format is documented, not snapshotted (`PS-SNAPSHOT`) |
| `FZ-Q2` | Existing code is a draft. Each public element needs keep/rename/move/redesign/drop. Green tests are not correctness | Still the working rule. This inventory does not issue those verdicts |
| `FZ-Q3` | Compact-core boundary was not decided in that block | Later `docs/architecture/core-boundary.md` states a companion split that the code does not match (`PD-CORE-SPLIT`) |
| `FZ-Q4` | Scale/high-load target was answered in that brief | Not re-measured. No load receipt in this item |
