# pplx-03 — детерминированная топологическая сортировка стадий

- Инструмент: perplexity-web `search`, 2026-09-27.
- Запрос: «deterministic topological sort with before/after constraints for middleware or pipeline stages, stable tie-break by id, Kahn algorithm with priority queue; prior art (Symfony event priorities, webpack tapable stage before, Rails before_action) for plugin stage ordering anchors»
- Источники ответа: не указаны.

## Ответ (дословно, сокращён)

Your proposed design is sound: model each plugin stage as a node, translate every before/after declaration into a directed edge, then run Kahn’s algorithm with a min-priority queue keyed by stable stage ID. […] When multiple nodes have zero in-degree, pop the smallest ID first. That makes the result the lexicographically smallest valid order by ID for the graph’s constraints […] If fewer than V nodes are emitted, report a cycle and identify the unresolved nodes […]
Suggested contract: unique stable IDs, reject duplicates; unknown IDs are configuration errors; deduplicate repeated edges; use (priority, id) only if priority is documented; result independent of registration order, hash-map iteration order and discovery order. One distinction: “stable” can mean preserving registration order among ties or producing the same order regardless of registration order. A stable-ID tie-break gives the latter; Symfony’s equal-priority behavior gives the former.

## Использование

Алгоритм (не внешний факт, требующий первичного источника) — проверен worked example дизайнера (`artifacts/P06-design/facts/pipeline-worked-example.out` §2: порядок не зависит от порядка регистрации).
