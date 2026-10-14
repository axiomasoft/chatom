# P2 — ревью Grok, проход 1 (полный)

Ревьюер: grok/grok-4.7 (model_id `grok-4.7-build`), reasoning_effort `high`, context_window 256000 — по записи сессии
`~/.grok/sessions/%2Fhome%2Fvostrikov%2Fprojects%2Fpackages%2Fchatom/01a135ee-2df9-72a2-969c-620817daa8dd/updates.jsonl`.
Поток: `P2-grok-r1.jsonl`, exit 0. Вердикт ревьюера: FINDINGS (3).

| # | sev | пункт | находка | проверка исполнителя | итог |
|---|-----|-------|---------|----------------------|------|
| 1 | high | P2.8 | LockOrderTest красный: seat раньше target на 14 операциях; I4-гейт не видит `ForumActorGuard` | `scripts/t pgsql tests/Integration/Pipelines/LockOrderTest.php`: красный, 15 нарушений «target after seat» (на sqlite тест skip — репро ревьюера эмулировало SQL) | подтверждено; по существу — предикат строже реального механизма (канал сериализует). Решение D26 (уточнение I1), код операций не менялся |
| 2 | high | P2.8 | предикат отвергает taxonomy → channel и повторную блокировку канала; матрица не даёт taxonomy; пустые списки проходят | подтверждено теми же прогоном (message.send, create-topic) | исправлено: предикат переписан (канал первый после taxonomy; shared-канал только read.mark), добавлен тест create-topic с категорией/тегом; vacuous для `channel.create`/`delete-subscription` — осознанно (нет строки канала) |
| 3 | medium | P2.8 | rescore `current: true` блокирует голоса, но не reply count и видимость accepted | mysql: тест «counts the replies as committed now» красный (1 вместо 0) без фикса, зелёный с ним | подтверждено, исправлено: `currentReplyCountByChannel`, `visibleMessageIds(current:)` под `sharedLock` |

Обязательные проверки (D23, D24, R8-грамматика, P2.9): без находок. P2.1–P2.6: дефектов не воспроизведено.
