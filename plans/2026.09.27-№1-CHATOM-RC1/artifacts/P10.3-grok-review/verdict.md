**findings:2**

## Findings

### 1. P1, CONFIRMED — статусы `HttpException` вне шести кодов становятся HTTP 500 `internal_error`

`packages/core/src/ChatomServiceProvider.php:544-566`

Ветка `HttpExceptionInterface` сохраняет только 401, 403, 404, 405, 422 и 429. Любой другой статус уходит в `ErrorCode::InternalError`, а `Problem::json()` получает статус из `ErrorStatus::http()` для категории `Internal`, то есть 500. Исходный статус при этом отбрасывается.

Срабатывает до привязки маршрута: `route()` ещё `null`, а `isChatomHttp()` (`ChatomServiceProvider.php:585-590`) считает запрос chatom-запросом, если путь совпал с любым маршрутом `chatom.*` без учёта метода.

Конкретные входы:

- Тело больше `post_max_size`. Глобальный `ValidatePostSize` выбрасывает `PostTooLargeException` со статусом 413 (`vendor/laravel/framework/src/Illuminate/Http/Exceptions/PostTooLargeException.php:8-20`) до роутера. `POST /api/v1/chatom/channels/{channel}/attachments` получает 500 `internal_error` и общий `detail`. Доменное `attachments.too_large` сюда не относится: это `ChatomException` категории `TooLarge`, она по-прежнему отдаёт 413.
- Режим обслуживания. `PreventRequestsDuringMaintenance` выбрасывает `HttpException` 503 до роутера. Любой URL `chatom.*` получает 500 `internal_error`. Заголовок `Retry-After` из данных обслуживания копируется на этот 500 (`ChatomServiceProvider.php:556`).
- `TokenMismatchException` готовится Laravel как `HttpException` 419 и тоже становится 500, если маршрут попал в web-группу со CSRF.

`HttpException` входит в `$internalDontReport` обработчика Laravel, поэтому такой 500 не пишется в лог. В OpenAPI у операций отдельно объявлены ответы 413 и 503 как `application/problem+json`, но эти framework-исключения их не производят.

Исправление в том же `match`: для `HttpExceptionInterface` оставлять `getStatusCode()`. 413 вести в код категории `TooLarge`, 503 — в код категории `Unavailable`. В `default` не подменять статус кодом `internal_error`.

### 2. P2, CONFIRMED — безопасный текст доменной ошибки 5xx заменяется общей фразой

`packages/core/src/Http/Internal/Contract/Problem.php:26`

`detail` заменяется на `An internal error occurred.` при любом статусе от 500, в том числе когда `renderChatomException()` уже передал сообщение `ChatomException`.

Вход: загрузка вложения при драйвере `null`. `NullStorageDriver::store()` (`packages/core/src/Storage/Internal/Drivers/NullStorageDriver.php:22-25`) выбрасывает `StorageDriverUnavailableException` с текстом про драйвер `[null]` и настройку `chatom.drivers.storage`. Ответ: HTTP 503, `code=storage_driver_unavailable`, `detail=An internal error occurred.` Тот же срез действует на `feature_unavailable` (501) и на `forum.space_misconfigured` (500).

D19 §5 задаёт `detail` как уже проверенное сообщение исключения, а общий текст 5xx — только вне `app.debug`. Сообщение `ChatomException` этим фильтром не является: секреты отсекаются в конструкторе исключения, а сам текст несёт причину. Общая ветка рендерера и так передаёт общую фразу для необработанного `Throwable`; проверка в `RouteConformanceTest` прячет `SECRET` именно для `RuntimeException`. Маска в `Problem::json` для этого пути лишняя и стирает доменные 5xx.

Исправление: убрать подмену в `Problem::json`. Для необработанного исключения общую фразу оставить в рендерере. Для `ChatomException` отдавать `getMessage()` вместе с его кодом и статусом категории.

## Что проверено и дефектом не является

Проблема RFC 9457 собирается с `type=urn:chatom:problem:<code>`, reason-phrase в `title`, `status`, `code`, `instance=path`, `Content-Type: application/problem+json`. Чужой именованный маршрут не перехватывается. 405 до binding ищется через `Route::matches($request, false)`. `Retry-After` сохраняется у `ThrottleRequestsException` и у `RateLimitExceededException`. `message_rejected` несёт `reason`. `HttpError::validation()` и `HttpError::abort()` бросают `HttpResponseException`, его перехватывает `Route::run()` и не отдаёт в общий рендерер.

`ActorRef` стоит в REST-ресурсах сообщения, участника, реакции, pin, mention-обёртки, recovery (`sender`, `member`, `reactor`, `removed_members`), presence online, форумных flag, topic, subscription, read-state и search. Снимок recovery остаётся одним producer; `history_cursor` добавляет HTTP-адаптер отдельно от checkpoint. Пустые PHP-массивы для существующих полей закрыты схемами (`reaction_summary` и `extra_data` равны `true`, request `content` допускает `array`).

OpenAPI разложен по core, attachments, forum, presence и search. Тела запросов вынесены в `json-schema/requests`, `$id` имеет вид `urn:chatom:schema:<package>:json-schema/...`. Core не ссылается на схемы плагинов. Агрегатор сортирует пакеты, ловит конфликт path/method и operationId, неразрешённый URN и чужую схему из core. `error-code.json` собран из enum-ов, коды плагинов уже с префиксом (`attachments.too_large`, `forum.space_misconfigured`). `error.json` удалён. POST и PUT подписки оба описаны ответами 200 и 201. If-Match остаётся у core, скрытие форумного сообщения требует `revision` в теле. В списке изменений нет TS-клиента и `rest-wire.md`. Статические `OpenApiResponse::$operations` и `$covered` ограничены testkit.

## Проверки и границы

По логам на диске: conformance — exit 0, 12 passed, 110 assertions (в задании было 11 и 104, лог новее). `contracts`, `error-codes`, golden-update, api-manifest, contract-fixtures, testkit-js и wire-scan — exit 0. `packages.exit` на момент конца чтения — 0. `composer check` во время чтения перезапускался и ещё шёл; `composer-check.exit` равен 2 и относится к предыдущему прогону, текущий лог обрезан новым запуском. Промежуточный снимок того лога показывал падения `DocsClaimGateTest` и `GlossaryTest`. Повторный read-only прогон claim gate сейчас даёт `ok=true`, 15 claims, 0 errors. Glossary заново не гонялся.

Pest и HTTP я не запускал. Выводы по 413 и 503 получены трассировкой текущего исходника и кода Laravel 12 в `vendor`. Пока шло чтение, соседний процесс правил `tests/Support/Security/MatrixEntries.php` и `tests/Integration/Security/authorization-matrix.php`; отчёт относится к исходнику, прочитанному в конце прохода.
