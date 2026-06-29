---
paths:
  - "tests/**"
---

При работе с тестами (глубина — скиллы `php:laravel-testing`, `php:test-isolation-guard`):

- Прогон только `vendor/bin/pest` (хост-специфика проекта), не bare `php`.
- Тест-фреймворк проекта — `pest`: прочитай 1–2 существующих теста и зеркаль их стиль (PHPUnit — классы `extends TestCase`; Pest — `it()/test()`-функции).
- Это **Laravel-пакет** (`chatom/core`), не приложение: тесты идут через **Orchestra Testbench** (`^9`), без `php artisan`. БД — **SQLite in-memory**, бизнес-сервисы — на **Null-драйверах** (`NullBroadcastDriver` и пр.), без реального Redis/S3.
- Слои тестов: Unit (DTO, `ChannelTypeDefinition::allows`, pipes с моками), Feature (Pest + Testbench, end-to-end на SQLite + Null), **Arch** (`tests/Arch`, Pest arch — охраняют границы слоёв; не ослаблять инварианты).
- На изменённое поведение — тест; существующие проверки не ослаблять.
