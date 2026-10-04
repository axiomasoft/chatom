## Вердикт: GREEN

P10.2 соответствует D19 §4, спецификации пункта и уточнению D21. Дефектов реализации нет.

## Соответствие Standard Webhooks v1

Доставка подписывает ровно те байты, которые уходят в HTTP. `DeliverWebhook::handle()` строит тело один раз (`DeliverWebhook.php:78`, `:150–175`) и передаёт его в `send()`. Заголовки собираются один раз на попытку (`:191–208`) и повторяются на каждом редиректе (`:210–247`). Повторная попытка заново входит в `send()` и берёт новый `now()`.

`webhook-id` и `id` конверта — это `webhook_deliveries.event_id`. Fan-out пишет один и тот же `eventId` всем назначениям (`WebhookFanout.php:136–139`). Повторы и redrive не меняют строку доставки: `DlqRedrive::apply()` только возвращает ту же строку в `pending` (`DlqRedrive.php:129–136`).

Подпись — `v1,` + base64(HMAC-SHA256) от `{id}.{timestamp}.{body}`, ключ — strict base64 после `whsec_` (`WebhookSignature.php:13–18`). Текущий секрет первый, предыдущий через пробел (`:28–34`). Это совпадает с `standard-webhooks/standard-webhooks` v1.0.2: библиотека декодирует `whsec_`, подписывает ту же строку и принимает любую `v1`-подпись из списка (`vendor/standard-webhooks/standard-webhooks/libraries/php/src/Webhook.php:27–73`). Окно библиотеки — 300 секунд, проверка времени идёт до MAC (`:76–90`), поэтому контроль `time() - 301` в conformance-тесте действительно отвергает протухший timestamp.

`Secret::fromString` принимает только `^whsec_[A-Za-z0-9+/]+={0,2}$` с декодированной длиной 24–64 байт (`Secret.php:23–30`). `EndpointAudience::create` и `rotateSecret` без секрета генерируют `whsec_` + base64 от 32 случайных байт (`EndpointAudience.php:58–59`, `:218–219`). `reveal()` вызывается только в момент HMAC и записи в шифрованную колонку, не сохраняется в свойствах подписи.

Граница grace — строго до дедлайна: `previous_secret_expires_at <= $at` исключает секрет (`EncryptedColumnSecretStore.php:35–37`). Ротация по-прежнему увеличивает `revision` (`:57`); `DeliveryGate` подавляет снимок со старым `destination_revision` (`DeliveryGate.php:34–38`). Так и задумано в D21.

`SignatureVerdict`, `canonical()` и `verify()` удалены. Своего верификатора нет. `WebhookDispatcher::sign` остаётся внутренним HMAC и доставку не подписывает (`WebhookDispatcher.php:62–65`).

Ветка тела без конверта удалена. Зарегистрированные domain-события имеют `webhook: true`. Семейства с `webhook: false` — viewer или ephemeral, и `EventEnvelope::wrap()` для них конверт строит (`EventEnvelope.php:55–57`). Сырой `data` больше не уходит.

Ядро не импортирует webhooks. `standard-webhooks/standard-webhooks` и npm `standardwebhooks` стоят только в dev-зависимостях. Транспортная нейтральность ядра сохранена.

## Негативные контроли и смежные швы

Conformance-тест гоняет живую доставку через reference verifier: оба секрета в grace, один секрет в момент дедлайна, одинаковые тело и заголовки на 307, `Content-Type: application/cloudevents+json; charset=utf-8`, валидация `envelope.json` и `message.created.json` через Opis (`StandardWebhooksConformanceTest.php:59–84`). Отдельно отвергаются лишний байт тела, timestamp старше 301 секунды, чужой `webhook-id`, чужой `whsec_` и HMAC по строке `whsec_` без base64-decode.

Кросс-языковой вектор `tests/Fixtures/Contracts/webhooks.json` (в том числе `Привет 🌍`) совпадает у `WebhookSignature`, PHP-библиотеки и `standardwebhooks` 1.1.1. Vitest фиксирует время фикстуры, чтобы окно библиотеки не мешало.

No-leak при `zend.exception_ignore_args=0` сканирует сообщение, trace и аргументы кадров (`SecretNoLeakTest.php:58–127`). `#[SensitiveParameter]` стоит на секретах `Secret`, подписи, ротации и хранилища.

Egress, лимит редиректов, ретраи и DLQ не менялись. Заголовки `chatom-delivery-id`, `chatom-endpoint-revision`, `chatom-key-version` не входят в MAC, как и задано.

## Доказательства

| Проверка | Итог |
|---|---|
| `packages/webhooks` pest | 186 passed, 2 skipped — PostgreSQL lease/fan-out |
| `tests/Integration/Security` | 1209 passed |
| testkit vitest и `/tmp/chatom-p10-testkit.log` | 7 passed, включая `webhooks.test.ts` |
| `check-wire.py` | `Webhook protocol scan GREEN` |
| Широкий `X-Chatom-Actor` | оставлен в `legacy-diagnostic.log`, по D21 не является критерием |
| `composer check` | К началу отчёта процесс уже завершился. Лог доходит до последнего шага `@test`: Pint passed, PHPStan `[OK]`, Rector dry-run `[OK]`, генераторы схем/манифестов/доков ok, pest **2284 passed, 37 skipped**. Composer обрывает цепочку на первой ошибке, pest — последний шаг |

Предупреждение PHPStan о `phpstan_turbo-8.4.so` («Dynamic loading not supported») не повлияло на `[OK]`.

`composer-install.log` обновляет транзитивные пакеты, потому что корневой `composer.lock` в gitignore. В diff зависимостей только dev-зависимость `standard-webhooks/standard-webhooks:^1.0.2` и `standardwebhooks@1.1.1` в `pnpm-lock.yaml`. Зафиксированного обновления платформы нет.

## Объём и пределы

Прочитаны спецификация P10.2, D19 §4, D21, весь `full-work.diff` (37 файлов, +215/−401, плюс три новых файла) и итоговый код подписи, доставки, секретов, ротации, fan-out, redrive, gate, dispatcher, conformance/no-leak/protocol-тестов, фикстуры, docs `webhooks.md` и `events-and-commands.md`, `check-wire.py` и библиотека v1.0.2.

Отдельного теста на два разных timestamp двух попыток нет: новый timestamp следует из того, что заголовки создаются внутри каждого `send()`. `UPGRADING.md` ещё говорит, что заголовки переедут в P10.2; этот раздел по плану принадлежит P10.6, код и `docs/realtime/webhooks.md` уже описывают новый протокол. Редиректы 301/302/303 по-прежнему повторяют POST — это прежнее поведение цикла, не изменение P10.2.

Тесты этой сессией заново не запускались. Внешние сервисы и MCP не использовались.
