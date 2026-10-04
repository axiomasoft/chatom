# P00.2 — Surface catalog @ `e5b0183aae2026ddefb881f0931262e24e5e7b6a`

## Reproduce

Из корня репозитория; образ `chatom-php84` (PHP 8.4.25, assertions включены), отдельный detached worktree на указанном коммите:

```bash
PLAN="$PWD/plans/2026.09.26-№1-CHATOM-STABLE-API"
WT=/tmp/chatom-p00-01a0e282/chatom-p00-catalog
git worktree add --detach "$WT" HEAD
PHP84G=(docker run --label chatom.p00.thread=01a0e282 -v "$WT":/app -v "$PLAN":/plan -v "$PWD/.git":"$PWD/.git" -w /app -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -e HOME=/tmp --network host chatom-php84)
"${PHP84G[@]}" composer update --no-interaction --prefer-dist
mkdir -p "$WT/var/p00"
for n in 1 2; do
  node "$PLAN/artifacts/P00/scripts/ts-imports.mjs" --root="$WT" --out="$WT/var/p00/ts-$n.json"
  "${PHP84G[@]}" php /plan/artifacts/P00/scripts/surface-catalog.php --root=/app --out=/app/var/p00/cat-$n.json --ts=/app/var/p00/ts-$n.json
done
cmp "$WT/var/p00/ts-1.json" "$WT/var/p00/ts-2.json"
cmp "$WT/var/p00/cat-1.json" "$WT/var/p00/cat-2.json"
diff <(jq -S 'del(.generator)' "$WT/var/p00/cat-1.json") <(jq -S . "$PLAN/artifacts/P00-design/facts/surface-catalog.expected.json")
```

Оба `cmp` и сравнение с неизменённым эталоном дизайна: exit 0. Product inputs (`packages`, `tests/Arch`, `clients`) не менялись после `18fdea8`.
Parser `nikic/php-parser v5.9.0`; script SHA-256 `00b10ca8bf1a7c5267ee3544ae73e3cc95ee178eb35f2601d1930dd8b28ce818`. Обе PHP-копии прошли lint; PHP/TS-копии побайтно совпадают с исходниками дизайна.

Первый запуск старого генератора завершился assertion при `CallLike::getArgs()` для first-class callable. По поручению владельца продолжить работу качественно исправлен исходник генератора и его точная копия: callable references исключены перед чтением аргументов. Assertions не отключались, vendor и эталон не менялись. Исторический F12 checkpoint и подтверждённый blocked event сохранены в коммите `e5b0183` и journal; текущий успешный запуск — attempt 2. Ограниченный ремонт Task runtime сохранён в owning repository коммитом `8431b219` (207 тестов GREEN).

`composer why nikic/php-parser` — фактический resolve (шаблон ожидал устаревшее число строк):

```text
pestphp/pest-plugin-mutate          v4.0.1   requires  nikic/php-parser (^5.6.1)
phpunit/php-code-coverage           12.5.7   requires  nikic/php-parser (^5.7.0)
psy/psysh                           v0.12.24 requires  nikic/php-parser (^5.0 || ^4.0)
sebastian/complexity                5.0.0    requires  nikic/php-parser (^5.0)
sebastian/lines-of-code             4.0.1    requires  nikic/php-parser (^5.7.0)
symfony/translation                 v8.1.5   conflicts nikic/php-parser (<5.0)
ta-tikoma/phpunit-architecture-test 0.8.7    requires  nikic/php-parser (^4.18.0 || ^5.0.0)
```

Независимый regex-подсчёт tracked PHP declarations: 537, совпадает с JSON. Self-check (seed 20260927):

| FQCN | Consumer | Подтверждение |
| --- | --- | --- |
| Chatom\Enums\Repair\RepairOutcome | delivery | packages/delivery/src/Services/Webhooks/DlqRedrive.php:9:use Chatom\Enums\Repair\RepairOutcome; |
| Chatom\Events\Messages\MessageEdited | forum | packages/forum/src/ForumServiceProvider.php:10:use Chatom\Events\Messages\MessageEdited; |
| Chatom\Models\Concerns\HasChatomPanel | forum | packages/forum/src/Models/Panel/ForumAttachment.php:8:use Chatom\Models\Concerns\HasChatomPanel; |

Disposable worktree удалён после сохранения каталога и проверок. Изменения основного worktree ограничены этой папкой плана.

## Сводка

| Группа | Значение | Количество |
| --- | --- | --- |
| by_package | attachments | 8 |
| by_package | core | 342 |
| by_package | delivery | 27 |
| by_package | forum | 136 |
| by_package | poll | 9 |
| by_package | presence | 5 |
| by_package | push | 1 |
| by_package | search | 4 |
| by_package | voice | 5 |
| by_kind | class | 462 |
| by_kind | enum | 34 |
| by_kind | interface | 31 |
| by_kind | trait | 10 |
| layer | contract | 31 |
| layer | data | 14 |
| layer | facade | 1 |
| layer | implementer-public | 221 |
| layer | internal-core | 59 |
| layer | unknown | 211 |
| Всего | types | 537 |
| Snapshot | in_api_snapshot | 99 |
| Признак | final_classes | 436 |
| Признак | nonfinal_classes | 26 |
| Признак | abstract | 4 |
| Признак | readonly | 207 |

Все числа получены из JSON командами `jq` из examples §6–7 и группировкой `.types` по `kind`, `layer`, `final`, `abstract`, `readonly`. Non-final classes включают abstract; окончательная Api/Spi/Internal классификация относится к P04.

## Матрица пакет→пакет (PHP)

| Источник | Цель | Ссылок |
| --- | --- | --- |
| attachments | core | 45 |
| core | attachments | 4 |
| delivery | core | 66 |
| forum | attachments | 1 |
| forum | core | 225 |
| poll | core | 21 |
| presence | core | 14 |
| search | core | 22 |
| voice | core | 8 |

## Матрица workspace→workspace (TS)

| Источник | Цель | Ссылок |
| --- | --- | --- |
| forum | client | 5 |
| forum | poll | 1 |
| forum | vue | 4 |
| playground | client | 9 |
| playground | forum | 4 |
| playground | poll | 3 |
| playground | voice | 2 |
| playground | vue | 9 |
| poll | client | 3 |
| poll | vue | 4 |
| react | client | 17 |
| react | vue | 1 |
| voice | client | 3 |
| voice | vue | 2 |
| vue | client | 45 |
| widget | client | 2 |
| widget | vue | 3 |

## Топ-30 межпакетных core-типов (кандидаты #[Spi] для P04)

| FQCN | Использующие пакеты |
| --- | --- |
| Chatom\Support\Config | attachments, delivery, forum, poll, search |
| Chatom\ChatManager | attachments, delivery, presence, search |
| Chatom\Chatom | attachments, forum, presence, search |
| Chatom\Exceptions\Channels\ChannelNotFoundException | attachments, forum, presence, search |
| Chatom\Http\Controllers\Controller | attachments, forum, presence, search |
| Chatom\Models\Channels\Channel | attachments, forum, presence, search |
| Chatom\Models\Concerns\HasChatomKey | attachments, delivery, forum, poll |
| Chatom\Models\Messages\Message | attachments, forum, poll, search |
| Chatom\Panels\Panel | attachments, delivery, forum, poll |
| Chatom\Panels\PanelRegistry | attachments, delivery, forum, search |
| Chatom\Policies\Panels\PanelPolicyResolver | attachments, forum, presence, search |
| Chatom\Contracts\Chatable | attachments, forum, poll |
| Chatom\Enums\Repair\RepairOutcome | delivery, forum, poll |
| Chatom\Support\PanelTransaction | attachments, delivery, forum |
| Chatom\Content\ChatomDocument | forum, poll |
| Chatom\Contracts\Attachments\AttachmentProbe | attachments, voice |
| Chatom\Contracts\Audit\AuditRecorder | delivery, forum |
| Chatom\Contracts\Extensions\ExtensionPayload | poll, voice |
| Chatom\Contracts\IdStrategy | forum, poll |
| Chatom\Contracts\Messages\MessageRepository | forum, search |
| Chatom\Contracts\Repair\ProjectionRebuilder | forum, poll |
| Chatom\Data\Audit\AuditRecord | delivery, forum |
| Chatom\Data\Repair\RepairManifest | forum, poll |
| Chatom\Data\Repair\RepairScope | forum, poll |
| Chatom\Enums\Attachments\AttachmentType | attachments, voice |
| Chatom\Enums\Audit\AuditAction | delivery, forum |
| Chatom\Enums\Telemetry\ProjectionCode | forum, poll |
| Chatom\Events\Messages\MessageDeleted | delivery, forum |
| Chatom\Events\Messages\MessageEdited | delivery, forum |
| Chatom\Exceptions\Messages\MessageRejectedException | attachments, forum |

## Foreign namespace (полный список)

| Пакет | FQCN |
| --- | --- |
| attachments | Chatom\Attachments\AttachmentsServiceProvider |
| attachments | Chatom\Attachments\Commands\SweepAttachmentsCommand |
| delivery | Chatom\Broadcasting\BroadcastDomainEvents |
| delivery | Chatom\Console\Commands\RedriveCommand |
| delivery | Chatom\Console\Commands\RelayCommand |
| delivery | Chatom\Delivery\DeliveryServiceProvider |
| delivery | Chatom\Delivery\DispatchingOutboundSink |
| delivery | Chatom\Drivers\Broadcast\LaravelEchoBroadcastDriver |
| delivery | Chatom\Drivers\Broadcast\RedisBroadcastDriver |
| search | Chatom\Drivers\Search\DatabaseSearchDriver |
| attachments | Chatom\Drivers\Storage\FlysystemStorageDriver |
| attachments | Chatom\Http\Controllers\AttachmentController |
| presence | Chatom\Http\Controllers\PresenceController |
| search | Chatom\Http\Controllers\SearchController |
| presence | Chatom\Http\Controllers\TypingController |
| attachments | Chatom\Http\Requests\UploadAttachmentRequest |
| delivery | Chatom\Jobs\DeliverWebhook |
| attachments | Chatom\Models\Attachments\Attachment |
| delivery | Chatom\Models\Webhooks\OutboxMessage |
| delivery | Chatom\Models\Webhooks\WebhookDelivery |
| delivery | Chatom\Models\Webhooks\WebhookEndpoint |
| presence | Chatom\Presence\CachePresenceStore |
| presence | Chatom\Presence\Package\PresenceServiceProvider |
| presence | Chatom\Presence\RedisPresenceStore |
| attachments | Chatom\Repositories\Attachments\EloquentAttachmentStoreRepository |
| search | Chatom\Search\SearchServiceProvider |
| attachments | Chatom\Services\Attachments\AttachmentService |
| search | Chatom\Services\Messages\SearchService |
| delivery | Chatom\Services\Webhooks\DeliveryAttempt |
| delivery | Chatom\Services\Webhooks\DeliveryGate |
| delivery | Chatom\Services\Webhooks\DeliveryIntent |
| delivery | Chatom\Services\Webhooks\DlqRedrive |
| delivery | Chatom\Services\Webhooks\EgressDecision |
| delivery | Chatom\Services\Webhooks\EndpointAudience |
| delivery | Chatom\Services\Webhooks\EventIntentFanout |
| delivery | Chatom\Services\Webhooks\FanoutOutcome |
| delivery | Chatom\Services\Webhooks\OutboxRelay |
| delivery | Chatom\Services\Webhooks\PayloadAudience |
| delivery | Chatom\Services\Webhooks\SignatureVerdict |
| delivery | Chatom\Services\Webhooks\SystemDnsResolver |
| delivery | Chatom\Services\Webhooks\WebhookDispatcher |
| delivery | Chatom\Services\Webhooks\WebhookEgress |
| delivery | Chatom\Services\Webhooks\WebhookSignature |
| delivery | Chatom\Services\Webhooks\WebhookStorage |

## Владельцы поверхностей и конфликты

| Поверхность | Количество |
| --- | --- |
| artisan | 13 |
| config_keys | 35 |
| event_wire | 37 |
| publish_tags | 4 |
| routes | 47 |
| tables | 28 |

| Поверхность | Имя | Owners |
| --- | --- | --- |
| config_keys | auth.providers | — |
| config_keys | chatom | — |
| config_keys | chatom-attachments.installed | — |
| config_keys | database.connections | — |
| config_keys | database.default | — |

Таблицы delivery/attachments объявлены в core (`PanelTablesBuilder`); миграции delivery остаются unresolved. Статический owner отражает место декларации, не разрешение feature-пакету писать в core-таблицы. Dynamic значения ниже исключены из доказательства единственного владельца.

## Unresolved

| Kind | Место |
| --- | --- |
| config | packages/core/src/Panels/Panel.php:334 |
| config | packages/core/src/Panels/Panel.php:355 |
| config | packages/core/src/Panels/Panel.php:590 |
| table | packages/core/src/Schema/PanelTablesBuilder.php:114 |
| table | packages/core/src/Schema/PanelTablesBuilder.php:149 |
| config | packages/core/src/Support/Config.php:22 |
| config | packages/core/src/Support/Config.php:291 |
| config | packages/core/src/Support/Config.php:32 |
| config | packages/core/src/Support/Config.php:81 |
| config | packages/core/src/Support/Config.php:89 |
| table | packages/delivery/database/migrations/2024_01_01_000008_create_chatom_outbox_table.php:14 |
| table | packages/delivery/database/migrations/2024_01_01_000009_create_chatom_webhook_endpoints_table.php:14 |
| table | packages/delivery/database/migrations/2024_01_01_000010_create_chatom_webhook_deliveries_table.php:14 |
| config | packages/forum/src/Pipeline/Pipes/ContentLimitsPipe.php:121 |

## Расхождения

Каталог совпадает с design expected JSON целиком, кроме измеренной секции `generator`. F01 подтверждён: 537 типов, 44 foreign в attachments/delivery/presence/search. Уникальных core FQCN в imports forum/poll/voice: 60; межпакетно используемых core-типов по `used_by`: 97. Это разные выборки, поэтому «~60» из раннего обзора нельзя использовать как точный размер SPI.

`layer` взят из `ArchitectureGateScanner` по D-P00-06/ADR-0004, а не выведен из доступности PHP класса. public-surface описывает facade/contracts/data; implementer-public модели, события и support-типы требуют явной классификации в P04. Обратная зависимость core→attachments (4 ссылок) и foreign namespace — вход для переносов P02 и переименований P03. React→Vue включает CSS import и отражён как workspace-зависимость.

Изменений продукта и manifest нет. Изменение SHA генератора относительно исторического runbook объяснено ремонтом callable guard выше; семантического drift каталога нет. Большой эталон сравнивался инструментом на диске, без загрузки его содержимого в model context.
