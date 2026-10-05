# P10 — самостоятельное ревью с исправлениями, 2026-10-05

Проверена вся фаза P10.1–P10.7 и её интеграционные стыки. Найдены и исправлены шесть дефектов. Итоговые проверки прошли: 159 PHP-тестов, 323 JS-теста, генерация контрактов, статические проверки, сборки и публикационные проверки изменённых SDK. Изменения находятся в рабочем дереве.

Основание: поручение владельца «выполни тогда ревью всей фазы с автоисправлениями, но сторонние ревью не подключай. Работай оптимально». Ревью выполнено текущим агентом; внешние модели и дополнительные агенты не вызывались. Применены quality:code-review и laravel-testing:test-isolation-guard. Все PHP-запуски используют APP_ENV=testing и SQLite :memory:.

Сравнение фазы: `afcaa39394f675a58989a010d6b46b8c52acfb75` → `5973c58d672a164abf79b50ac50bd0f7dca27e27`. Прочитаны план P10, D19, D25, результаты предыдущего P10.7 и относящиеся к стыкам документы и реализации. Проверены происхождение актора, CloudEvents и идентификаторы, приватные проекции, маршруты и RFC 9457, OpenAPI/AsyncAPI и генерация TS, Standard Webhooks, recovery, дедупликация и клиентские представления. Предыдущая история закрытия P10.7 и исходные FINDINGS сохранены; этот документ — новый отчёт владельцу, а не независимый вердикт или изменение task acceptance.

## Исправленные находки

| ID | Приоритет | Воспроизведение и последствия | Исправление |
| --- | --- | --- | --- |
| R1 | P2 | Typing start/stop/start/stop в одной секунде даёт четыре события с двумя идентификаторами. CE-дедупликация отбрасывает повторный start и stop. Регрессия до исправления: unique identities 2 вместо 4. | TypingService выделяет UUID7 каждому новому событию. Два typing golden-файла обновлены вручную. |
| R2 | P2 | Vue useReadReceipts ищет члена по `42`, хотя P10 хранит его по `user:42`; unreadCount возвращает 0 вместо 7. | Ключ приведён к типизированной идентичности. Проверены реакция на прочтение, смена пользователя и отсутствие пользователя. |
| R3 | P2 | Recovery содержит сообщение position=17, но store устанавливает position=0. Канонический порядковый номер теряется при восстановлении. | replaceRecoverySnapshot сохраняет row.position. Регрессия проверяет position=17 и revision=4. |
| R4 | P2 | Первое живое message.created с ненулевой chatomposition создаёт запись position=0; входящая revision также заменяется на 1. | CE position передаётся в notice; начальная запись сохраняет position/revision. Дополнительно проверено, что допустимый envelope с revision=5 не откатывается последующим edit revision=4. Обычный PHP-производитель создаёт сообщения с начальной revision=1; пример с revision=5 проверяет контракт читателя. |
| R5 | P1 | PHP JsonResource и OpenAPI возвращают `{data: resource}`, тогда как SDK core/forum ожидают resource. Отправленное сообщение получает undefined вместо server id; forum topic теряет slug, модерация/read/subscriptions возвращают неправильную форму. До исправления упали четыре core и шесть forum проверок. | Декодирование в методах ресурсов; поддержка плоских ответов существующих хостов сохранена. Forum getTopic объединяет data темы с posts, сохраняя cursor meta. CursorPage, recovery, vote и extension actions продолжают возвращать свои объявленные формы. |
| R6 | P2 | Демо виджета не реализует recovery: watch падает при чтении checkpoint из undefined. Incoming/reaction события остаются сырыми и отклоняются CE-читателем. | Mock поддерживает recovery, позиции и обязательные поля ресурсов, типизированный reactor, CE-события и REST resource envelope. Сохранены начальные счётчики реакций. Добавлен сценарий история → входящее сообщение → реакция; demo включено в typecheck. |

R5 исправляет существующий дефект интеграции, обнаруженный при проверке нового стыка PHP/OpenAPI/TS. Новые публичные методы, schema-поля, маршруты и зависимости не добавлены.

Требование уникальности source/id для отдельных событий подтверждено [CloudEvents 1.0.2](https://github.com/cloudevents/spec/blob/v1.0.2/cloudevents/spec.md). Подписи сверены с [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md), ошибки — с [RFC 9457](https://www.rfc-editor.org/rfc/rfc9457.html) и живыми ответами.

## Проверки

| Область | Результат | Лог |
| --- | --- | --- |
| Все first-party операции, реальные event producers, actor isolation, AsyncAPI projection, REST/event golden, fixture parity | 109 PHP tests / 1879 assertions | php-contracts.log |
| Ошибки, ранее исправленная утечка receipt contention при обоих debug modes, PHP API manifests/classification | 32 PHP tests / 106 assertions | php-errors-api.log |
| Core event schemas, bounded recovery, revoked membership, скрытые/удалённые тела, две сессии, отдельный space | 13 PHP tests / 230 assertions | php-core-recovery.log |
| Подписи, ротация, grace deadline, секреты, envelope identity | 5 PHP tests / 38 assertions | php-webhooks.log |
| Core / Vue / React / widget | 107 / 97 / 22 / 10 JS tests | js-core.log |
| Forum core / Vue | 50 JS tests | forum-client.log |
| Poll / voice-message / playground | 14 / 15 / 8 JS tests | companion-clients.log |
| build-contracts --check, generate:wire --check, AsyncAPI parser | PASS; 25 generated files current; 0 AsyncAPI errors | generation.log |
| PHP Pint, PHPStan, Rector: изменённый PHP source; Pint также проверяет новый PHP тест | PASS | php-style.log, php-analysis.log, php-refactor.log |
| Core/forum ESLint и TS; дополнительные клиенты и playground TS | PASS | js-lint.log, client-types.log, companion-clients.log |
| Core/forum builds, publint, attw ESM, size-limit | PASS | build-core.log, forum-client.log, publication.log |
| Публичные JS exports после новых сборок | PASS, snapshot unchanged | fresh-client-surface.log |
| Последнее изменение mock: сохранение seed reactions, новый сценарий, TS, ESLint | PASS | widget-demo-final.log |

Итоговые наборы посчитаны без повторного включения точечных прогонов. Для новых дефектов сначала наблюдалось падение соответствующей регрессии, затем выполнены проверки исправленной реализации.

Промежуточные `*.initial.log`, `*.wrong-cwd.log` и `*.before-types.log` содержат исправленные ошибки подготовки: типизация нового теста/mock, lint замечания, запуск package Pest из корня вместо каталога пакета, удаление declarations командой build:core. Типы восстановлены build:types с finalize из packages/core; итоговые publint/attw и проверки зависимых клиентов прошли. Это не оставшиеся продуктовые дефекты.

Полный монорепозиторный Composer test и браузерный E2E не запускались. Проверены реальные PHP-ответы и producers, изолированные package tests, клиентские и компонентные сценарии; демо проверено через SDK с FakeTransport. Существующее ограничение core_only recovery на проекции расширений остаётся отдельным ранее принятым объёмом работ. Посторонние изменения в настройках и skills сохранены.

SHA-256 изменённых файлов сохранены в source-digests.json. Машинный итог проверок — validation.json.
