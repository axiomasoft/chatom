---
type: adr
tags: [chatomio, opensource, adr, chat-panel, registry]
created: 2026-06-23
updated: 2026-06-23
status: proposed
---

# ADR-006 — ChatPanel Registry

> [!info] Связанные документы
> ← [[Architecture_Chatom]] | ← [[ADR-005 Channel Types as Config Entities]]

## Статус

**Proposed**

---

## Контекст

ChatomIo Core предоставляет базовую модель чата (channels, messages, members) с единой схемой таблиц и единым pipeline отправки. На практике у потребителей пакета возникает потребность во встроенных чатах, **изолированных по домену**:

- Чат внутри задачи CRM (`crm_tasks` → собственные таблицы `crm_task_channels`, `crm_task_messages`, ...)
- Чат поддержки к заказу (`orders_chat_*`)
- Чат модерации контента (`content_review_chat_*`)

Стандартный подход через **polymorphic morph** (`chatable_type` / `chatable_id`) приводит к:
1. Засорению базовых таблиц (все домены пишут в одни `channels` / `messages`).
2. Невозможности добавить **domain-specific колонки** без alter на общей таблице.
3. Сложности с партиционированием и индексами под конкретный домен.
4. Отсутствию изолированной точки для подмены pipeline-логики конкретной панели.

**Цель ADR:** определить механизм **ChatPanel** — именованной, изолированной конфигурации чата, которая:
- использует **собственные таблицы** (генерируются через консольную команду);
- имеет **собственный набор pipeline-pipes** и channel type;
- регистрируется в центральном реестре `ChatPanelRegistry`;
- остаётся опциональной — базовый чат через дефолтный panel (`default`) продолжает работать без изменений.

---

## Решение

### 1. `ChatPanel` — объект конфигурации панели

```php
final readonly class ChatPanel
{
    public function __construct(
        /** Уникальный строковый ключ панели: 'default', 'crm_tasks', 'support' */
        public string $name,

        /** Prefix для таблиц (null = глобальные таблицы chatom_*) */
        public ?string $tablePrefix = null,

        /** Channel type по умолчанию для каналов, создаваемых через эту панель */
        public string $channelType = 'messaging',

        /** Участники: FQCN класса, реализующего Chatable (для авторизации и резолва) */
        public string $participantModel = '',

        /** Дополнительные pipes поверх глобального pipeline */
        public array $extraPipes = [],

        /** Дополнительные колонки для миграции (column_name => MigrationColumnDefinition) */
        public array $extraColumns = [],

        /** ServiceProvider или Closure для регистрации кастомных драйверов панели */
        public ?string $serviceProvider = null,
    ) {}
}
```

### 2. `ChatPanelRegistry` — центральный реестр

```php
final class ChatPanelRegistry
{
    /** @var array<string, ChatPanel> */
    private array $panels = [];

    public function register(ChatPanel $panel): void;

    public function get(string $name): ChatPanel;   // throws UnknownPanelException

    public function has(string $name): bool;

    /** @return array<string, ChatPanel> */
    public function all(): array;

    /** Возвращает дефолтную панель ('default') */
    public function default(): ChatPanel;
}
```

Синглтон, биндится как `app(ChatPanelRegistry::class)`. Доступен через фасад:

```php
ChatomIo::panel('crm_tasks');          // → ChatPanel
ChatomIo::panels()->all();             // → array<string, ChatPanel>
```

### 3. Fluent-регистрация в `ChatomServiceProvider`

```php
// AppServiceProvider::boot()
use ChatomIo\Core\Facades\ChatomIo;
use ChatomIo\Core\Support\ChatPanel;

ChatomIo::registerPanel(
    ChatPanel::make('crm_tasks')
        ->tablePrefix('crm_task')               // таблицы: crm_task_channels, crm_task_messages ...
        ->channelType('messaging')
        ->participants(\App\Models\CrmTask::class)  // модель, к которой привязан чат
        ->extraPipes([\App\ChatomIo\Pipes\LogCrmActivity::class])
        ->extraColumns([
            'channels' => [
                'task_id' => 'foreignId()->constrained("crm_tasks")->cascadeOnDelete()',
                'priority' => 'tinyInteger()->default(0)',
            ],
            'messages' => [
                'is_internal' => 'boolean()->default(false)',
            ],
        ])
);

// Дефолтная панель — базовые таблицы chatom_*, без префикса
ChatomIo::registerPanel(
    ChatPanel::make('default')
        ->channelType('messaging')
        ->participants(\App\Models\User::class)
);
```

### 4. Генерация миграций через artisan-команду

```bash
php artisan chatomio:make-panel crm_tasks
php artisan chatomio:make-panel crm_tasks --force   # перезаписать существующие
```

Команда `MakePanelCommand`:
1. Читает `ChatPanelRegistry::get('crm_tasks')`.
2. Берёт шаблоны базовых миграций ядра (channels, messages, members, reads, reactions, attachments, pins).
3. Применяет `tablePrefix` → `{prefix}_channels`, `{prefix}_messages` и т.д.
4. Добавляет `extraColumns` в нужные таблицы.
5. Публикует файлы в `database/migrations/{timestamp}_create_{prefix}_chat_tables.php`.

```php
final class MakePanelCommand extends Command
{
    protected $signature = 'chatomio:make-panel {panel : Ключ панели из реестра} {--force}';
    protected $description = 'Сгенерировать миграции для ChatPanel';

    public function handle(ChatPanelRegistry $registry): int
    {
        $panel = $registry->get($this->argument('panel'));

        if ($panel->tablePrefix === null) {
            $this->error('Панель \'default\' использует глобальные таблицы. Миграция не требуется.');
            return self::FAILURE;
        }

        $generator = app(PanelMigrationGenerator::class);
        $paths = $generator->generate($panel, force: $this->option('force'));

        foreach ($paths as $path) {
            $this->info("Создан: {$path}");
        }

        return self::SUCCESS;
    }
}
```

### 5. Изоляция таблиц — `PanelTableResolver`

Репозитории и модели получают имена таблиц через `PanelTableResolver::table(string $panel, string $table)`:

```php
final class PanelTableResolver
{
    public function table(string $panelName, string $baseTable): string
    {
        $panel = app(ChatPanelRegistry::class)->get($panelName);

        return $panel->tablePrefix
            ? "{$panel->tablePrefix}_{$baseTable}"
            : "chatom_{$baseTable}";
    }
}
```

Модели Eloquent конфигурируют `$table` через контейнер — аналогично механизму `config('chatom.models.*')` (ADR-004 / Spatie-паттерн).

### 6. Pipeline на уровне панели

`MessageService::send(SendMessageData $data)` принимает `$data->panel` (строка, default = `'default'`). Перед запуском pipeline собирается цепочка:

```
global_pipes (из config('chatom.pipeline.send_message'))
  + channel_type_extra_pipes (из ChannelTypeDefinition::extraPipes)
  + panel_extra_pipes (из ChatPanel::extraPipes)
```

Правило приоритета: global → channel_type → panel. Pipes могут быть помечены `queued` — аналогично глобальным.

```php
final readonly class SendMessageData
{
    public function __construct(
        public string $channelId,
        public Chatable $sender,
        public string $body,
        public string $panel = 'default',    // ← новое поле
        // ...
    ) {}
}
```

---

## Последствия

### Положительные

- **Изоляция данных** — каждый домен-чат живёт в своих таблицах, без засорения базовых.
- **Гибкость схемы** — `extraColumns` позволяют добавлять domain-specific поля без alter глобальных таблиц.
- **Расширяемость pipeline** — `extraPipes` на уровне панели не требуют патчей ядра.
- **Обратная совместимость** — существующий код без `->panel()` продолжает работать через `'default'`.
- **Консистентность** — один механизм вместо россыпи morph-связей; авторизация, broadcast, webhooks работают единообразно.

### Отрицательные / Риски

- **Рост числа таблиц** — при большом количестве панелей БД разрастается; документировать ограничение (рекомендуемый max ~10 панелей в рамках одного проекта).
- **Сложность миграций** — `PanelMigrationGenerator` должен корректно обрабатывать версионирование, `--force` и конфликты. Требует зрелого тестового покрытия.
- **ChatPanel — конфигурация, не Eloquent-модель** — нет runtime-регистрации через API, только код. Это намеренное ограничение.

---

## Отклонённые альтернативы

| Альтернатива | Причина отклонения |
|:---|:---|
| Polymorphic morph в базовых таблицах | Засоряет таблицы, нет изоляции схемы, сложнее индексирование |
| Отдельный пакет per-domain | Дублирование кода, нет единого API |
| JSON `context` в `channels.extra_data` | Не даёт типизированных колонок и FK-связей |
| Tenancy (stancl/tenancy) | Избыточно, решает другую задачу (multi-tenant), а не domain-isolation |
