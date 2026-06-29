---
type: spec
tags: [chatomio, opensource, chat-panel, registry, migration-generator]
created: 2026-06-23
updated: 2026-06-23
---

# ChatomIo — ChatPanel Registry

> [!info] Связанные документы
> ← [[Architecture_Chatom]] | ← [[ADR-006 ChatPanel Registry]] | ← [[Package Structure]]

ChatPanel — механизм **именованных, изолированных конфигураций чата** внутри одного ChatomIo Core. Каждая панель получает собственные таблицы, собственный pipeline и собственные участников. Базовый чат продолжает работать через панель `'default'` без изменений.

---

## Зачем

| Сценарий | Без ChatPanel | С ChatPanel |
|:---|:---|:---|
| Чат задач CRM | Morph-связи в `chatom_channels`, засоряют таблицу | `crm_task_channels`, изолировано |
| Domain-specific поля | ALTER на глобальной таблице | `extraColumns` в панели |
| Кастомные pipe для домена | Глобальный pipeline или fork | `extraPipes` в панели |
| Партиционирование | Невозможно без разделения таблиц | Отдельные таблицы на уровне схемы |

---

## Быстрый старт

### 1. Зарегистрировать панель

```php
// AppServiceProvider::boot()
use ChatomIo\Core\Facades\ChatomIo;
use ChatomIo\Core\Support\ChatPanel;

ChatomIo::registerPanel(
    ChatPanel::make('crm_tasks')
        ->tablePrefix('crm_task')
        ->channelType('messaging')
        ->participants(\App\Models\User::class)
        ->extraColumns([
            'channels' => [
                'task_id' => 'foreignId()->constrained("crm_tasks")->cascadeOnDelete()',
            ],
        ])
);
```

### 2. Сгенерировать миграции

```bash
php artisan chatomio:make-panel crm_tasks
```

Генерирует файл `database/migrations/YYYY_MM_DD_HHMMSS_create_crm_task_chat_tables.php` с таблицами:

| Базовая | Результат |
|:---|:---|
| `channels` | `crm_task_channels` |
| `channel_members` | `crm_task_channel_members` |
| `messages` | `crm_task_messages` |
| `message_reads` | `crm_task_message_reads` |
| `reactions` | `crm_task_reactions` |
| `attachments` | `crm_task_attachments` |
| `pins` | `crm_task_pins` |

`extraColumns` добавляются автоматически в соответствующие таблицы.

### 3. Отправить сообщение через панель

```php
use ChatomIo\Core\Data\SendMessageData;
use ChatomIo\Core\Facades\ChatomIo;

ChatomIo::messages()->send(new SendMessageData(
    channelId: $channel->id,
    sender: $user,
    body: 'Привет!',
    panel: 'crm_tasks',
));
```

---

## Fluent API `ChatPanel::make()`

```php
ChatPanel::make(string $name)
    ->tablePrefix(string $prefix)                  // префикс таблиц
    ->channelType(string $type)                    // channel type из ChannelTypeRegistry
    ->participants(string $modelClass)             // FQCN модели участников
    ->extraPipes(array $pipes)                     // доп. pipes после глобального pipeline
    ->extraColumns(array $columns)                 // доп. колонки по таблицам
    ->serviceProvider(string $providerClass)       // кастомный провайдер панели
```

---

## Структура файлов (добавляется в Package Structure)

```
src/
├── Support/
│   ├── ChatPanel.php                 # объект конфигурации (readonly)
│   ├── ChatPanelRegistry.php         # реестр панелей (singleton)
│   └── PanelTableResolver.php        # резолвит имена таблиц по панели
├── Console/
│   └── Commands/
│       ├── MakePanelCommand.php      # chatomio:make-panel {panel} {--force}
│       └── PanelMigrationGenerator.php  # генерация файлов миграции
└── Exceptions/
    └── UnknownPanelException.php     # get() на незарегистрированную панель
```

---

## Pipeline на уровне панели

При вызове `MessageService::send($data)` итоговый pipeline строится как:

```
[global_pipes из config]
  + [channel_type::extraPipes]
  + [panel::extraPipes]
```

Пример для панели `crm_tasks` с дополнительным pipe:

```php
->extraPipes([
    \App\ChatomIo\Pipes\LogCrmActivity::class,    // логирует в crm_activity_log
    \App\ChatomIo\Pipes\NotifyCrmAssignee::class, // шлёт push ответственному
])
```

Pipes должны реализовывать `ChatomIo\Core\Contracts\MessagePipe`.

---

## Пример: интеграция с FlexCRM

```php
// FlexCrmServiceProvider::boot()
ChatomIo::registerPanel(
    ChatPanel::make('flex_crm_tasks')
        ->tablePrefix('flex_crm_task')
        ->channelType('support')
        ->participants(\FlexCrm\Models\Agent::class)
        ->extraPipes([
            \FlexCrm\ChatomIo\Pipes\AssignToTask::class,
            \FlexCrm\ChatomIo\Pipes\UpdateTaskStatus::class,
        ])
        ->extraColumns([
            'channels' => [
                'task_id'    => 'foreignId()->constrained("flex_crm_tasks")->cascadeOnDelete()',
                'department' => 'string()->nullable()',
            ],
            'messages' => [
                'is_internal' => 'boolean()->default(false)',
                'resolution'  => 'string()->nullable()',
            ],
        ])
);
```

```bash
php artisan chatomio:make-panel flex_crm_tasks
# → database/migrations/..._create_flex_crm_task_chat_tables.php
```

---

## Ограничения

- **Только code-time регистрация** — панели регистрируются в `ServiceProvider::boot()`, нет runtime-регистрации через API.
- **Рекомендуемый максимум ~10 панелей** на проект — при большем количестве рассмотреть partitioning базовых таблиц.
- **`default`-панель не поддерживает `tablePrefix`** — использует глобальные таблицы `chatom_*`.
- **`extraColumns` — только новые колонки** — изменение типа существующих колонок через механизм панели не поддерживается.
