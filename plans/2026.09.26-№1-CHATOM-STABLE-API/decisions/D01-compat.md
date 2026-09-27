---
id: D01
date: 2026-09-26
status: superseded
item: P00.4
items: [P00.4, P02.1, P07.3, P14.4]
supersedes: []
superseded_by: D16
---
# D01 — Сохранять ли совместимость с v0.5.0 (FQCN, таблицы, wire, npm)? (Q-COMPAT)

**Actor:** plan-design/frontier/high (claude-opus-5-5)
**Evidence:** RAG:— `findings/00-audit-verification.md`, `findings/01-repo-baseline.md`; RAG:✅ `research/01-external-research.md` (captures `artifacts/research-rag/`)

## Решение

**Предложение (default, если владелец не ответит в P00.4):** Нет. 0.5.0 нигде не опубликован (Packagist/npm пусты, GitHub приватный — `artifacts/research-rag/http-01-registry-probes.md`); все переносы без алиасов; upgrade-путь 0.5→1.0 не делается; следующий тег — `1.0.0-rc.1`.

## Почему

Альтернативы: Сохранить алиасы и upgrade-путь — дорого и оставляет мусор в 1.0; нет потребителей, которым это нужно.

Решение принимается владельцем в P00.4; без ответа применяется default (кроме owner-only действий),
новой записью со `status: accepted`, `supersedes: [D01]`.

## Consequences

Все фазы; прежде всего P02, P03, P07 (сквош), P14 (release notes без migration guide).
