# pplx-08-laravel-queue-idempotency

- **Tool:** perplexity-web (search)
- **Date:** 2026-10-01
- **Session:** task:plan-design 2026.09.27-№1-CHATOM-RC1 P08 (claude-opus-5-5/high)
- **Query:** Laravel 12/13 queued job dispatch after database commit afterCommit, ShouldBeUnique uniqueId idempotency, ShouldBeUniqueUntilProcessing, best practice for idempotent message-triggered jobs
- **Status:** provenance only; contract-changing claims verified in `http-01-registry-probes.md` or marked in `research/P08-design-rag.md`.

## Answer (as received; long code samples and repeated prose condensed)

"Механизм","Для чего подходит","Чего не гарантирует"
"'->afterCommit()","Отложить dispatch до успешного commit; при rollback job не отправляется. Можно задать глобально через after_commit для queue connection.","Не делает атомарными commit в БД и отправку в брокер. Если процесс упадёт после commit, но до фактического dispatch, job может не попасть в очередь."
"ShouldBeUnique + uniqueId()","Не допустить одновременного присутствия в очереди jobs с одним ключом. Laravel держит lock до завершения job или исчерпания попыток; уникальные jobs требуют cache-драйв с atomic locks.","Не защищает от повторного выполнения уже взятой job, redelivery сообщения или повтора внешнего API-вызова. Это не durable inbox и не exactly-once."
"ShouldBeUniqueUntilProcessing","Снять unique-lock перед началом обработки, чтобы следующую job с тем же ключом можно было поставить, пока текущая работает.","Не обеспечивает дедупликацию обработки. Для параллельных запусков нужен WithoutOverlapping; для защиты бизнес-эффекта — идемпотентность."
