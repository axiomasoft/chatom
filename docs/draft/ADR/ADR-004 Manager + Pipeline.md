---
type: adr
project: ChatomIo OSS
status: accepted
created: 2026-06-12
updated: 2026-06-12
---

# ADR-004: Расширяемость — ChatManager (драйверы) + Pipeline (отправка сообщений)

## Контекст

Пакет должен расширяться без форка: замена транспорта (Reverb → Soketi → RoadRunner), хранилища (S3 → MinIO), вставка своей логики в путь сообщения (контент-фильтры, антиспам, биллинг-лимиты в коммерческой части). Нужны Laravel-native точки расширения.

## Решение

Два механизма под две разные задачи:

1. **`ChatManager`** (паттерн Laravel `Manager`, как Cache/Queue/Filesystem) — резолвит взаимозаменяемые реализации из `config('chatom.drivers.*')`: broadcast, storage, push, search. Кастомный драйвер регистрируется через `ChatomIo::extend('broadcast', 'roadrunner', fn () => ...)`.
2. **Laravel Pipeline** для `MessageService::send()` — упорядоченная цепочка pipes (нормализация → авторизация → фильтры → rate limit → persist → broadcast → webhooks). Список pipes читается из `config('chatom.pipeline.send_message')` — потребитель вставляет/убирает шаги. Отмена отправки — `MessageRejectedException` из любого pipe.

Правило выбора: **взаимозаменяемые реализации → Manager; упорядоченные шаги обработки → Pipeline; side-effects → Events.**

## Альтернативы

1. **Только Events для всего.** Отклонено: события не упорядочены и не могут модифицировать DTO по цепочке; отмена через события — антипаттерн (неявный control flow).
2. **Hooks/callbacks в config.** Отклонено: closures не сериализуются (config cache), нет тестируемости отдельных шагов.
3. **Прямой DI-binding интерфейсов без Manager.** Отклонено: один binding = один драйвер; Manager даёт несколько именованных драйверов одновременно (например, broadcast в Redis + лог в Null при тестах).

## Последствия

- (+) Коммерческая часть (AI-модерация, биллинг-лимиты) — это просто свои pipes и драйверы поверх OSS-ядра, без патчей
- (+) Каждый pipe — отдельный тестируемый класс с контрактом `MessagePipe`
- (−) Pipeline добавляет косвенность в чтение кода → схема пути сообщения обязательна в документации ([[Package Structure]], Message Lifecycle)
