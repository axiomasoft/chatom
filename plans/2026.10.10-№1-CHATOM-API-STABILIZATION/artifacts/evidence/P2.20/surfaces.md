# P2.20 — wire-строки карты перехода (transition-map.json → surfaces), HEAD da699db3

Каждая команда `verify` выполнена один раз на этом дереве либо покрыта полным прогоном V5 (`scripts/t all`, sqlite+pgsql+mysql, exit 0) / V7 (`pnpm quality:js`, exit 0).

| # | surface | строка | verify | результат | лог |
|:--|:--|:--|:--|:--|:--|
| 1 | rest | invisible private resource 403 → 404 | `pest tests/Integration/Security` | exit 0 | S4.log |
| 2 | rest | thread_root_id в view/resource/schema/TS | `pest tests/Golden && pnpm quality:js` | Golden — S5.log (exit 0), JS — V7 | S5.log, V7.log |
| 3 | rest | member targeting ActorRef | `pest tests/Integration/Http/MemberEndpointsTest.php` | exit 0 | S1.log |
| 4 | rest | unknown body fields presence/forum flag → 422 | `pest tests/Integration/Http/StrictBodyTest.php` | exit 0 | S2.log |
| 5 | rest | module error codes в owner schemas | `composer test:error-codes` | exit 0 | V2.log |
| 6 | rest | message.attachments = FileReference[] | `composer test:contracts` | exit 0 | V2.log |
| 7 | events | realtime chatom.space.{space}.channel.{id}, tenant prefix | `pest tests/Integration/Realtime && pnpm quality:js` | Realtime — S6.log (exit 0), JS — V7 | S6.log, V7.log |
| 8 | events | message.hidden / restored (D22) | `pest tests/Golden tests/Integration/Contracts` | exit 0 | S5.log |
| 9 | events | webhook 3xx: redirects off | `pest packages/webhooks/tests` | как написано из корня — exit 2: пакетные тесты идут со своим vendor (`ChatomConfig` без пакетного TestCase). Выполнено в пакете (`cd packages/webhooks && composer test`): 230 passed, exit 0 | S3.log |
| 10 | js | mention click callback (actor: ActorRef) | `pnpm quality:js` | exit 0 | V7.log |
| 11 | js | channelName / userChannelName(tenant) | `pnpm quality:js` | exit 0 | V7.log |
| 12 | js | UserId aliases → ActorRef | `pnpm quality:js` | exit 0 | V7.log |

Отклонение: строка 9 — команда `verify` в карте не воспроизводима из корня (S3 из корня = 172 failed); правильная форма — запуск в пакете. Поправка строки в transition-map.json не вносилась (генератор/pin target_sha256).
Примечание: `pnpm quality:js` требует node >=22.12; дефолтный node v22.11.0 падает в knip (ERR_REQUIRE_ESM) — прогон на v22.23.3 (nvm).
