# P05.3 — GREEN validation (2026-09-29)

Route: provider-attested Codex gpt-6-sol/high, original authorized P05.2/P05.3/P05.4 invocation. Run: d7757e6c98982935b34d297379dfe77c548dd72929c8d7b59a34558c854787b8.

| Carrier | Result |
| --- | --- |
| `composer check` | Exit 0; Pint, PHPStan, Rector dry-run, API reference, schemas GREEN; 674 passed, 4 PostgreSQL-only skipped, 4266 assertions; seed 1790676922. Log `var/p053-check-final.log`. |
| `composer test:packages` | Exit 0; all package suites and dependency analysers GREEN. Log `var/p053-packages.log`. |
| `composer test:golden` | Exit 0; 84 passed, 1 PostgreSQL-only skipped, 1330 assertions; seed 1790676460. No golden fixture diff. |
| `php scripts/generate-config-schema.php --check` | Exit 0; exactly attachments, core, forum, voice-message, webhooks. |
| `php scripts/generate-api-manifest.php --check` | Exit 0; 3 passed, 23 assertions. |
| `php scripts/docs-claim-gate.php` | OK; 317 fences, 15 claims. |
| Strict runtime-read gate / companion controls | Both NoRuntimeConfig tests and 3 companion tests GREEN (5 passed, 14 assertions); no baseline or update mode. |
| Deleted adapters and factory | Zero references to WebhooksConfig, AttachmentsConfig, Configuration\\Config or sharesDefaultSpace in shipped packages/tests/docs. |
| `git diff --check` | Exit 0. |

Self-check against P05.3: nine registered pure sections, bounded settings and attachment override checks; lazy provider compilation uses SettingsLookup; ordinary services use injection and framework/model seams resolve typed settings; published config tags declared by their owning packages; five generated schema files; temporary adapters and forum factory removed. D50 records the existing RouteSettings promotion and narrow test-only framework-write controls. No lifecycle/egress/plugin refactor.

Recovery: an old published Testbench migration still referenced deleted Config. Its SHA-256 cd91952fd35420ef402d770f893e23aeaad2ec6d2ac691bb904fc01f49c75fe0 matched the pre-P05.2 Git source. Only that ignored install artifact was moved to `/tmp/chatom-p053-stale-migration.eVJgWq/2024_01_01_000011_add_title_and_locked_at_to_chatom_channels_table.php`; package migration sources untouched. The backup is recoverable. Existing owner finding `findings/P01-P02-grok-audit.md` untouched and excluded from commits.
