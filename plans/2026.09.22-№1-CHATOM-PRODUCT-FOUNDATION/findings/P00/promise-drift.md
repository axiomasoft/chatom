# P00.2 promise drift

Observed: `2026-09-22T20:30:43Z`
HEAD: `f87659ffcadb869dc8770ea1045f39c535e3c05c`

Each row cites both sides. Source inspection is not a runtime proof. Classes: `docs-ahead`, `code-ahead`, `check-missing`, `consumer-unknown`, `contradiction`.

| ID | Class | Side A | Side B | Disposition |
|:--|:--|:--|:--|:--|
| `PD-SNAPSHOT` | `docs-ahead`, `check-missing` | `docs/reference/api-snapshot.md` says an executable reflection test compares `tests/Arch/__snapshots__/api-surface.snapshot.php` and that CI runs that comparison. Regeneration is `composer test:api-snapshot:update` / `CHATOM_UPDATE_API_SNAPSHOT=1`. `docs/reference/semver-policy.md` says this snapshot enforces the class table | `git ls-files` has no `api-surface.snapshot.php`. `composer.json` `scripts` has no `test:api-snapshot:update`. `.github/workflows/ci.yml` does not mention the env var. Arch tests check strict types, debug leftovers, contract-is-interface, exception parents, and enum namespace only | N06: the snapshot is described as present. The gate is not in the tree. No runtime was marked verified |
| `PD-API-MARKERS` | `check-missing` | SemVer policy: unmarked elements are `@internal`, and the snapshot enforces that marking | `rg @api packages --glob '*.php'` returned no files | The marker rule has no in-repo enforcer. Absence of `@api` is not by itself a list of public methods |
| `PD-UPGRADING` | `check-missing` | Deprecation policy requires `UPGRADING.md` at the repository root before a removal is announced | `UPGRADING.md` is not in the worktree. `CHANGELOG.md` is | No deprecation window was found to execute. The required file is still absent |
| `PD-FACADE-LIST` | `contradiction` | SemVer “facade-backed services” names `ChannelService`, `MessageService`, `ReactionService`, `PinService`, `ReadReceiptService` | `Chatom\Facades\Chatom` `@method` list adds `TypingService` and `PresenceService` and does not proxy `PinService`. `PinService.php` is still in core | Docs and the facade entrypoint disagree. Not a behavioural test |
| `PD-CORE-SPLIT` | `docs-ahead` | `docs/architecture/core-boundary.md` places attachments, presence, search, delivery/webhooks, and push in companion packages | Those units are still under `packages/core/src`: `Jobs/DeliverWebhook.php`, `Services/Webhooks/OutboxRelay.php`, `Services/Presence/PresenceService.php`, attachment and search code, and the core routes `presence.heartbeat`, `channels.search`, `channels.attachments` | N06: the boundary document describes a target split. The code still ships the units inside core. Forum/poll/voice are the actual companion packages |
| `PD-LOCKSTEP` | `contradiction` | SemVer “subpackages version in lockstep” says a feature package constraint on core is `self.version` | `packages/{forum,poll,voice}/composer.json` require `axioma-studio/chatom: *`. The root path repository pins every package at `0.1.0` | Declared lockstep and the manifests differ. No publish was observed |
| `PD-PHP-FLOOR` | `contradiction` | Library manifests declare `php: ^8.2`. D03 says Pest 4 must not raise that floor by itself | Locked `pestphp/pest` `v4.7.8` requires `php: ^8.3.0`. Locked `laravel/framework` `v13.32.0` requires `php: ^8.3`. CI still lists PHP 8.2 | Matrix drift recorded in P00.1. The library constraint was not edited |
| `PD-POSTGRES-LABEL` | `docs-ahead` | CI job name says `Laravel 12 (Postgres 16)` | The job runs `composer install` of the lock, and the lock is `laravel/framework` `v13.32.0` | A job label is not the resolved version. No suite was run |
| `PD-TS-FREEZE` | `consumer-unknown` | Archived freeze Q1: `clients/*` is outside that PHP freeze; wire format still binds a future SDK | Eight client workspaces exist. No golden wire snapshot is tracked (`PD-SNAPSHOT`) | Internal workspace dependencies are in the P00.1 matrix. External SDK consumers were not queried |
| `PD-REACT-CONSUMER` | `consumer-unknown` | `@chatom/react` is a publishable candidate with entrypoint `clients/react/src/index.ts` | No other workspace `package.json` depends on it. Playground depends on Vue packages, not React | In-repo consumer absent. External use unknown |
| `PD-WIDGET-DIST` | `docs-ahead` | `clients/widget/package.json` `exports` point at `dist/chatom-widget.*` | Source entry used for this inventory is `clients/widget/src/index.ts`. `dist/` is a build output, not a committed contract checked here | Package metadata and source entry are different paths. Build was not run |

N06 disposition: `PD-SNAPSHOT` and `PD-CORE-SPLIT` are the row-level form of “documents describe a target as already present.” C02/C03 details stay in `evidence/code-findings.md`; this file does not re-litigate them.

No row above marks a behaviour as verified. Pest, Vitest, Pint, and PHPStan were not run.
