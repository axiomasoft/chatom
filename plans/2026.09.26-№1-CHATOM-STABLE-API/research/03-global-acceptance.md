# Global Acceptance (PLAN3.P14 readiness checklist)

Источник: перенесено из plan.md при приведении к канону v2.


1. `composer check` + per-package `composer test`/`composer analyse` + `pnpm -r check` зелёные.
2. Для каждого FQCN/таблицы/config-ключа/npm-подпути/wire `type` однозначный пакет-владелец
   (manifest + негативные контроли).
3. Каждый не-internal PHP-тип классифицирован `#[Api]`/`#[Spi]`; companions используют только
   их (0 исключений в allowlist).
4. Синтетический плагин `Acme\ChatomBadge` (вне `Chatom\`) ставится отдельным Composer+npm
   пакетом, добавляет узел, схему, стадию, renderer — без единой правки core.
5. Fresh install ≡ install+sync (плагин добавлен позже) по нормализованной схеме для 2+ spaces.
6. Удаление mandatory стадии/перестановка/side effect в tx-фазе — ошибка компиляции.
7. Wire: все события валидны против JSON Schema; вебхуки проверяются reference-библиотекой
   Standard Webhooks; все маршруты — против OpenAPI.
8. Измеренный performance envelope опубликован; CI ловит регрессию > порога.
9. PHPStan max + strict на всех пакетах без baseline; MSI-пороги по зонам выполнены.
10. Packed artifacts каждого пакета устанавливаются в чистые Laravel/Vite приложения во всех
    объявленных комбинациях.
11. Бот-участник из отдельной таблицы (D31): `users` и `bots` с совпадающими id в одном канале
    различимы во всех поверхностях (схема, API, wire, TS); echo-bot отвечает на mention через
    Agent SPI без правки core; два бота не зацикливаются; `origin=agent` у их сообщений.
