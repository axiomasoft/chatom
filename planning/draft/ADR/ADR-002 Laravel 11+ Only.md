---
type: adr
project: ChatomIo OSS
status: accepted
created: 2026-06-12
updated: 2026-06-12
---

# ADR-002: Поддержка только Laravel 11+ (PHP 8.2+)

## Контекст

Открытый вопрос из [[Package Analysis]]: поддерживать ли Laravel 10. Каждая версия в матрице — это CI-джобы, условный код (`if (version)`), ограничение на API фреймворка.

## Решение

`composer.json`: `"php": "^8.2"`, `"laravel/framework": "^11.0|^12.0"`. Laravel 10 не поддерживаем ни в одном релизе.

## Альтернативы

1. **Laravel 10+.** Отклонено: L10 EOL с февраля 2025 (security — август 2025); Reverb — first-party только с 11; новый slim skeleton и `casts()`-метод упрощают код пакета.
2. **Только Laravel 12.** Отклонено: 11 — массовая production-версия 2025–2026, отсечение сужает adoption без выгоды (API 11/12 совместимы для нашего scope).

## Последствия

- (+) CI-матрица 2×2 (PHP 8.2/8.3 × L11/L12), никакого legacy-кода
- (+) Можно опираться на Reverb, `Model::casts()`, per-second rate limiting
- (−) Пользователи на L10 должны сначала обновить фреймворк — допустимо: пакет новый, legacy-базы нет
