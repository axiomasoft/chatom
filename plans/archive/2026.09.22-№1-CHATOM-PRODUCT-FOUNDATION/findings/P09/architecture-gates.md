# P09.4 architecture gates

Gates live in `tests/Arch/ArchitectureGatesTest.php` and `tests/Arch/Support/ArchitectureGateScanner.php`. Mutation fixtures are disposable copies under `tests/Arch/fixtures/gates/`. ADR-0004 owns allowlists.

| Rule | Live assertion | Mutation fixture | Restored |
|:--|:--|:--|:--|
| L1 core→companion | `companionImports(packages/core/src)` empty | `fixtures/gates/core-companion` (`use Chatom\Forum\…`) | live tree re-scanned empty |
| L3 internal-core import | companion `src/` empty for internal prefixes | `fixtures/gates/internal-core` (`use EloquentMessageRepository`) | forum `src/` empty |
| L4 foreign-table write | core does not `Schema::table` companion tables | `fixtures/gates/foreign-table` (`chatom_forum_topics`) | core empty for that table |
| Resources without I/O | no `DB::` / `::query(` / `->save(` in `*Resource.php` | `fixtures/gates/resource-query` | core resources empty |
| Config-cache-safe provider | `register()` has no route/migration/gate/event/publish/command I/O | `fixtures/gates/invalid-provider` (`loadRoutesFrom` in `register()`) | live providers empty |

`tests/Arch/PackageBoundaryTest.php` still runs as GATE-BOUNDARY for P02.5 and now delegates L1 to the same scanner.

Implementer-public prefixes are the ADR-0004 list. They are not a licence to import `Chatom\Reactions\` or `Chatom\Repositories\` from a companion.
