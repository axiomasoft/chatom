# P07.3 — ручной повтор Validation (2026-10-01)

Выполнен вручную по прямому указанию владельца, вне `task:plan-run`: runtime v0.26.0 отказывает в `--repeat-admission` (batch B07-C, `finalize-design --finish` блокируют inherited schema-ошибки плана). Journal, state, status и write-site коды **не менялись и не заполнялись**; item остаётся `🟠 Done with deviations`. Документ — только свидетельство прогона на HEAD `5a127e9b`, PHP 8.4.1.

| Проверка | Результат |
|:--|:--|
| `php scripts/generate-schema-migrations.php --check` | rc=0; core 10, attachments 1, webhooks 2, poll 2 (всего 15, ok) |
| `git ls-files packages/core/database/migrations \| wc -l` | 10 |
| `git grep` удалённых символов (builders/IdStrategy/…) в `packages tests docs` | пусто |
| `git grep "getAttribute('space')" packages/core` | пусто |
| `git grep fromStoredId\|actors.default_type\|actor_namespace` | 1 попадание: `tests/Golden/rename-map.json:24` (историческая карта переименований, данные, не код) — расхождение с Validation «пусто» |
| `generate-api-manifest.php --check` / `generate-config-schema.php --check` | rc=0 / 5 packages OK |
| `docs-claim-gate.php` | rc=0 |
| `pest tests/Unit/Schema tests/Integration/Schema` (sqlite) | 127 passed, 11 skipped (PG/MySQL), rc=0 |
| `packages/core: composer test IdempotencyReceiptStoreTest` | 11 passed, 1 skipped, rc=0 |

**Не выполнялось:** PostgreSQL/MySQL jobs (11+1 skipped), `composer check`, `test:packages`, `test:golden`, independent review. Их доказательства — P07.6 (root 902 passed, 10 packages, golden 84, PG17/MySQL 8.4).
