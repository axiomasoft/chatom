# Perplexity capture

Date: 2026-10-07
Tool: perplexity.search

## Query

Ответ только обычным текстом, без таблиц, до350слов на русском с URL первичных источников. GitHub Actions release/performance gates для Laravel package: (1) сейчас perf-smoke advisory, нужны5A/A на целевом runner прежде required; pinned ubuntu-24.04 vs ubuntu-latest, label не гарантирует fixed CPU; отдельные5 workflow jobs vs5 повторов одного job; (2) GitHub required status checks могут принимать neutral/skipped, а INCONCLUSIVE launcher возвращает0 сwarning — безопасно ли ставить такой raw check required? предложи отдельный decisive aggregate: PASS=success, FAIL=failure, INCONCLUSIVE=явно непринимающее состояние для обязательного гейта, без reruns; (3) release после freeze/readiness через ручное approved environment, публиковать exact tested digest artifacts, никогда rebuild на publish. Сравни альтернативы и дай конкретную рекомендацию; отдельные permissions push/dispatch/settings/publish остаются owner gates, сейчас remote changes запрещены. Никаких внешних действий, только источники/решение.

## Tool response (verbatim)

Рекомендация: оставить perf-smoke advisory до пяти A/A на целевом runner; обязательным сделать отдельный fail-closed aggregate. Release — только после freeze/readiness и ручного approval, публикацией проверенных байтов без rebuild. Внешних действий не выполнял.
- Квалификация runner
Предпочтительнее пять отдельных workflow jobs: для стандартных GitHub-hosted runners каждый job получает новую VM, поэтому проверяется межмашинная вариативность. Пять повторов внутри одного job характеризуют преимущественно внутримашинный шум; это не равноценная замена. A/A-пары выполняйте внутри каждого job. Пять A/A — ваш критерий квалификации, не гарантия GitHub.
ubuntu-24.04 предпочтительнее ubuntu-latest: фиксирует версию ОС, но не ревизию образа, конкретный CPU или производительность. Для строгого performance gate выделенный контролируемый runner предпочтительнее shared hosted; эксплуатация сложнее.https://docs.github.com/en/actions/reference/runners/github-hosted-runnershttps://github.com/actions/runner-images
- Обязательный decisive aggregate
Raw check небезопасен: INCONCLUSIVE с exit 0 становится success; warning ничего не блокирует. Более того, required checks принимают success, neutral и skipped.
Рекомендую отдельный job с needs всех измерительных jobs и if: always(), без continue-on-error и пропускающих условий. Он проверяет результаты jobs и структурированные отчёты: PASS → exit 0; FAIL → ненулевой exit; INCONCLUSIVE → тоже ненулевой exit, но отдельная диагностическая причина. Отсутствующий, повреждённый отчёт или skipped/cancelled producer — INCONCLUSIVE. Никаких автоматических reruns или выбора удачной попытки. Pending блокирует, но оставляет незавершённое ожидание; явный failure надёжнее и понятнее. Именно aggregate назначить required.https://docs.github.com/en/pull-requests/how-tos/merge-and-close-pull-requests/troubleshooting-required-status-checks
- Release и полномочия
После freeze один раз собрать artifacts, тестировать их, сохранить SHA/run ID/artifact ID и SHA-256 публикуемых файлов. Publish после readiness и approval environment скачивает именно эти artifacts, проверяет hashes с аварийным завершением при несовпадении и публикует без пересборки. Immutable artifacts предпочтительнее rebuild: последний создаёт новую, непроверенную поставку. Встроенная digest-проверка download лишь предупреждает — недостаточно.
Environment поставить непосредственно на publish job; запретить self-review и bypass, где доступны. Достаточно одного required reviewer, не всех.https://docs.github.com/actions/deployment/targeting-different-environments/using-environments-for-deploymenthttps://docs.github.com/en/actions/tutorials/store-and-share-datahttps://github.com/actions/upload-artifact
Push, dispatch, settings и publish остаются раздельными owner gates; approval environment их не заменяет. Сейчас remote changes запрещены.

Sources:
1. [github](https://docs.github.com/en/actions/reference/runners/github-hosted-runners)
2. [https://github.com/actions/runner-images](https://github.com/actions/runner-images)
3. [github](https://docs.github.com/en/pull-requests/how-tos/merge-and-close-pull-requests/troubleshooting-required-status-checks)
4. [github](https://docs.github.com/actions/deployment/targeting-different-environments/using-environments-for-deployment)
5. [https://docs.github.com/en/actions/tutorials/store-and-share-data](https://docs.github.com/en/actions/tutorials/store-and-share-data)
6. [https://github.com/actions/upload-artifact](https://github.com/actions/upload-artifact)

