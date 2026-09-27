# Dry run P02.2 (designer, 2026-09-26) — evidence, not execution

Environment: detached worktree of `18fdea8` in the session scratchpad, host PHP 8.3.33,
`composer install` at HEAD constraints (Pest 4, Rector 2.x from lock-free resolve), SQLite.
The real P02.2 runs after P01 (PHP 8.4 container, Pest 5) and P02.1 (vendor rename); the
mechanics below do not depend on those differences.

## Baseline before moves (serial `vendor/bin/pest`)

`Tests: 1 failed, 36 skipped, 1726 passed` — the failure is
`Tests\Consumers\P12\CandidateManifestTest` («candidate archive listing drift … 0.5.0.zip»):
PLAN1 0.5.0 candidate receipts no longer match the tree. P02.1 deletes these artifacts (D-P02-06).
`vendor/bin/pest --parallel` is not usable for this suite (shared SQLite/PG state: many ⨯);
always run serially. `vendor/bin/rector process --dry-run` reports 2 pre-existing files
(`ChatManager.php:31`, `MakePanelCommand.php:45`, rule `AddTypeToConstRector`) on HEAD too.

## Tool run (`artifacts/P02-design/scripts/move-classes.php`, map rows `item=P02.2`)

| Step | Result |
|:--|:--|
| `imports` | 5 files got explicit `use` for staying same-namespace siblings: `AttachmentController`, `PresenceController`, `TypingController`, `SearchController` (+`use Chatom\Http\Controllers\Controller;`), `UploadAttachmentRequest` (+`use Chatom\Http\Requests\ChatomFormRequest;`) |
| `rector` + `vendor/bin/rector process --config=var/p02/rector-P02.2.php` | 13 renames; `[OK] 35 files have been changed by Rector` |
| `relocate` | 18 rows; `__DIR__` paths recomputed (e.g. `AttachmentsServiceProvider`: `__DIR__.'/../../routes/api.php'` → `__DIR__.'/../routes/api.php'`) |
| `strings` | 49 files (docs, config string FQCNs, snapshots, scripts, comments) |
| manifests | `autoload.psr-4` of attachments/presence/search → `Chatom\<Pkg>\`; presence provider FQCN in `extra.laravel.providers` changed by `strings` |
| `composer update 'axioma-studio/*' 'chatom/*'` | required: path packages' PSR-4 is cached in `vendor/composer/installed.json`; `dump-autoload` alone is not enough |
| `verify` | exit 0 (no leftover old FQCN) |
| `vendor/bin/pint` | clean after run |
| `vendor/bin/phpstan analyse` | `[OK] No errors` (first attempt without the `__DIR__` fix: «Laravel framework bootstrap failed … packages/attachments/src/../../routes/api.php: Failed to open stream») |

## Tests after the tool run: `6 failed, 36 skipped, 1721 passed`

| Failing test | Cause | Prescribed fix (P02.2 runbook) |
|:--|:--|:--|
| `Tests\Arch\PackageBoundaryTest` «packages/core source never imports companion namespaces» | 4 core files now visibly reference `Chatom\Attachments\` (were hidden under `Chatom\Models\Attachments`): `Models/Messages/Message.php`, `Http/Resources/AttachmentResource.php`, `Console/Commands/MakePanelCommand.php`, `Capabilities/CapabilityCompiler.php` | temporary shrink-only allowlist `ArchitectureGateScanner::TEMPORARY_CORE_COMPANION_EDGES` with exactly these 4 paths; P02.4 empties and deletes it |
| `Tests\Arch\ArchitectureGatesTest` «L1 mutation: injected core→companion …» | same scan, same 4 files | same allowlist (the scanner applies it) |
| `Tests\Consumers\P12\CandidateManifestTest` | pre-existing | deleted in P02.1 |
| `Tests\Consumers\Docs\DocsClaimGateTest` «packed P12 core … describe different candidate bytes» | P12 claim hashes core source | P12 claims removed in P02.1 |
| `Tests\Feature\MakePanelCommandTest` «scaffolds a per-panel model…» | test builds `"use Chatom\\Models\\{$import};"` — interpolated, invisible to `strings` | case `CrmAttachment` expects `use Chatom\Attachments\Models\Attachment;` (test assertion uses full FQCN per case) |
| `Tests\Feature\PackageGraphTest` «ships extracted classes from…» | asserts `psr-4 == ['Chatom\\' => 'src/']` and old paths | expected map becomes `Chatom\<Pkg>\`; paths from move map (`Repositories/EloquentAttachmentStoreRepository.php`, `CachePresenceStore.php`, `Services/SearchService.php`, providers at `src/<Pkg>ServiceProvider.php`); delivery row stays until P02.3 |

Hidden edge found: `packages/forum/src/Models/Panel/ForumAttachment.php` extends the attachments
model (forum → attachments without a Composer require) → D-P02-09.
