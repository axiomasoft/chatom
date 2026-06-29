---
type: docmap
tags: [chatomio, opensource, docmap]
created: 2026-06-22
updated: 2026-06-22
---

# 🗺️ Документация ChatomIo OSS (карта)

> [!info] Vault-only карта публичных доков. Не синкается.
> ChatomIo OSS пока без код-репозитория и VitePress — `docs-public/` это заглушка.
> После создания репо (`chatom/core` или `academici/chatom`, см. [[Открытые вопросы (Chatom)]] OQ-OSS-1) и VitePress: заполнить таблицу зеркалом sidebar (`docs/.vitepress/config.ts`) как `[[docs-public/…]]` wikilinks. Связи графа правим только здесь, не трогая синкаемый контент.

## Публичные доки (план v1.0)

Состав по [[Roadmap]] v1.0 (TODO — уточнить при создании репо):

- README — установка, quickstart
- ARCHITECTURE.md — Open-Core, слои, паттерны (источник: [[Architecture_Chatom]])
- CONTRIBUTING.md — процесс контрибуции
- CHANGELOG — SemVer ([[ADR-002 Laravel 11+ Only]])
- API Reference — VitePress-сайт (источник: [[Contracts]], [[Package Structure]])
- Примеры интеграции — example-app (Reverb + Vue 3)

→ control tower: [[Chatom]]
