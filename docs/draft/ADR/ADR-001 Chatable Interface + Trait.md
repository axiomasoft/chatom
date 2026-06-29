---
type: adr
project: ChatomIo OSS
status: accepted
created: 2026-06-12
updated: 2026-06-12
---

# ADR-001: Привязка пользователя — интерфейс `Chatable` + опциональный трейт

## Контекст

Пакет не владеет моделью пользователя — её приносит приложение-потребитель (Laravel `User`, кастомная модель On-Premise, headless-интеграция через corex/messenger). В [[Package Analysis]] открыт вопрос: trait-invasion как у musonza/chat (`Messagable`) или чистый резолвер без трейта. Нужен и type-safety на уровне контрактов, и DX «подключил за две строки».

## Решение

Три уровня, от обязательного к опциональному:

1. **Интерфейс `Chatable`** (бывш. `ChatomUserContract`) — единственное, что обязан реализовать пользовательский класс. Все сервисы пакета типизированы на `Chatable`.
2. **Трейт `InteractsWithChatom`** — опциональная дефолтная реализация `Chatable` для Eloquent-моделей (`getChatomId()` → `getKey()`, и т.д.) + хелперы (`channels()`, `unreadCount()`).
3. **`UserResolver`** — контракт для headless-кейсов (On-Premise custom mapper, F-OP-1): резолв пользователя из запроса/по id без Eloquent.

Паттерн spatie/laravel-medialibrary: `HasMedia` (интерфейс) + `InteractsWithMedia` (трейт).

## Альтернативы

1. **Только трейт (musonza-стиль).** Отклонено: невозможно типизировать сервисы, не работает для не-Eloquent пользователей (headless, внешние ID).
2. **Только резолвер без интерфейса на модели.** Отклонено: теряется DX (`$user->channels()`), каждый потребитель пишет boilerplate.

## Последствия

- (+) Type-safety + минимальный порог входа + headless-совместимость
- (−) Два способа сделать одно и то же → в документации зафиксировать: трейт — default path, резолвер — escape hatch
- (→) Переименование в [[Contracts]]: `ChatomUserContract` → `Chatable`, `UserResolverInterface` → `UserResolver`
