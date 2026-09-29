# P06.2 — Completion Notes

Удалён статический `SpaceTransaction`; все callers используют существующий dual-port `ConnectionSpaceTransactions` через `SpaceTransactions`. Сигнатуры P04/P06.1 (`assertSame`) и выбор объявленной connection сохранены; добавлен `Space::spaceId()`.

Receipt WORK использует Laravel nested transaction/savepoint: rollback удаляет callbacks неуспешной работы и закрывает leaked levels до caller baseline. Raw claim-savepoint `chatom_receipt` сохранён. `StoreReceiptGate` подключён в контейнер; webhook fanout регистрирует after-commit через порт. Перенос send/node на runner остаётся scope P06.3/P06.4.

| Проверка | Результат | Evidence |
| --- | --- | --- |
| F-P06-01 до фикса | **1 failed**, callback fired = 1 вместо 0 | [regression-red.log](regression-red.log) |
| SQLite affected transaction/schema/arch | 35 passed, 142 assertions | [sqlite-focused.log](sqlite-focused.log) |
| SQLite receipt store | 12 passed, 52 assertions | [sqlite-core-receipts.log](sqlite-core-receipts.log) |
| Финальные PG dual-port/savepoint/callback/gate | 11 passed, 71 assertions | [postgres-focused.log](postgres-focused.log) |
| Архитектурный гейт | 2 passed; live 0 violations, fixture line 9 | [architecture.log](architecture.log) |
| Static transaction grep | 0 matches; git grep exit 1, assertion exit 0 | [no-static-transactions.log](no-static-transactions.log) |
| PG core Evidence | 32 passed, 1 SQLite-only harness skipped | [postgres-core-evidence.log](postgres-core-evidence.log) |
| PG space/attachments Evidence | 4 passed | [postgres-space-evidence.log](postgres-space-evidence.log) |
| PG webhooks Evidence | 2 passed | [postgres-webhooks-evidence.log](postgres-webhooks-evidence.log) |
| API manifest | exit 0 | [api-manifest.log](api-manifest.log) |
| composer check | lint/analyse/refactor/API/config GREEN; 743 passed, 4 profile skips | [composer-check.log](composer-check.log) |
| composer test:packages | all 10 packages + dependency gates exit 0; 1241 passed, 35 profile skips | [composer-packages.log](composer-packages.log) |
| composer test:golden | 84 passed, 1 profile skip; no golden changes | [composer-golden.log](composer-golden.log) |
| Independent review | codex/gpt-6-astra/high GREEN, 0 actionable findings | [review.md](review.md) |

review: codex/gpt-6-astra GREEN (high, fresh actor/context, model != executor).

PHP 8.4.25 Docker runner; PostgreSQL 17 disposable database with `_test` suffix; test aliases use isolated schemas. General Composer suites use their supported SQLite profile; dedicated PostgreSQL race and transaction proofs use real isolated PostgreSQL. Preflight and cleanup: `scripts/db-test-env.sh`. Intentional profile skips are detailed in review.md, including the PostgreSQL schema golden.

Existing assertions retained. Custom schema/receipt spaces are declared before port use. Testkit actors register actor providers and race hold-pipe contributions before compilation; immutable extension registry and materialized receipt actor fixture use existing P05 contracts. Earlier failed fixture/profile attempts are retained separately. Raw-savepoint fixture excluded from Pint/PHPStan/Rector. API manifest/reference regenerated and checked; no TypeScript or wire changes.

Owner's pre-existing dirty plan work is preserved. Product/config/tests/API docs and these evidence artifacts form the scoped commit; shared dirty plan carriers remain in the worktree.

**Checkpoint:** artifacts/P06.2-execution/completion.md
**Authorized scope:** P06.2 complete. Successor B06-C is a recommendation and has not started.

write-site: pre_mutation: allow · pre_final: allow
