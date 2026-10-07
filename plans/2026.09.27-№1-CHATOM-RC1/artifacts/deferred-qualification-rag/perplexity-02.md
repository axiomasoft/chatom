# Perplexity capture

Date: 2026-10-07
Tool: perplexity.search

## Query

RAG для финальной performance-квалификации PHP/Laravel package. Обязательства проекта уже заданы: 7 сбалансированных same-host пар A/B на каждый из4профилей; historical qualification FAIL при median ratio>=1.05 независимо от delta; PR FAIL при ratio>=1.20 ANDdelta>=5ms; MAD>0.10=INCONCLUSIVE, FAIL приоритет; никакого rerun-until-green. Сравни варианты и порекомендуй: изолированный выделенный стабильный Docker host vs изменчивый shared CI runner для strict5%; что фиксировать (CPU/OS/runtime/dependencies/dataset/commit/limits/raw samples), как честно трактовать INCONCLUSIVE, и почему это operational gate, а не универсальное доказательство отсутствия регрессий. Отдельно SeaweedFS S3 sweep: command exit/pending0 vs проверка отсутствия каждого original staging blob по сохранённому inventory. Требуются первичные official docs/source или original research (Kalibera/Jones), не советы блогов. Не меняй policy-пороги и не советуй дополнительные замеры сейчас. Ответ на русском <=450слов со ссылками.

## Tool response (verbatim)

"Вариант","Для strict 5%"
"Выделенный host без конкурирующих jobs","Предпочтителен: контролируемые CPU, фоновые процессы, runtime и ограничения"
"Изменчивый shared runner","Менее пригоден: изменения нагрузки и окружения могут соперничать с проверяемым эффектом"

