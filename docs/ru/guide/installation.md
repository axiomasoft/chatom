---
title: Установка
---

# Установка

Установите chatom в существующее Laravel-приложение через Composer, затем выполните единственную команду первого запуска, которая публикует конфиг, выбирает стратегию первичного ключа и прогоняет миграции. chatom **headless** — он никогда не владеет вашей таблицей пользователей, поэтому единственная связка, которую вы добавляете, — это реализация контракта [`Chatable`](#step-3-make-your-user-chatable-headless-identity) на вашей модели-актёре.

[[toc]]

## Требования

| Требование | Ограничение |
| --- | --- |
| PHP | `^8.2` |
| Laravel | `^11.0` или `^12.0` (`illuminate/*` `^11.0\|^12.0`) |
| База данных | **Postgres в первую очередь**; SQLite работает (включая `:memory:` для тестов) |

chatom не тянет за собой сторонних рантайм-зависимостей помимо фреймворка — ему нужны только `illuminate/console`, `illuminate/contracts`, `illuminate/database`, `illuminate/http`, `illuminate/queue` и `illuminate/support`.

::: tip Выбор базы данных
Схема построена переносимо (`$table->json(...)` для столбцов `settings`, `reaction_summary`, `meta` и опционального запасного столбца `extra_data`), что отображается в `jsonb` на PostgreSQL и в JSON/`text`-столбец на SQLite. Postgres — рекомендуемая цель для продакшена; SQLite полностью поддерживается и именно на нём прогоняется собственный набор тестов пакета (`DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`).
:::

## Шаг 1 — Подключите пакет

```sh
composer require axioma-studio/chatom
```

Сервис-провайдер `Chatom\ChatomServiceProvider` обнаруживается автоматически (зарегистрирован в `extra.laravel.providers` в `composer.json` пакета), поэтому добавлять что-либо в `bootstrap/providers.php` не нужно.

## Шаг 2 — Запустите установщик

```sh
php artisan chatom:install
```

`chatom:install` — это дружелюбная команда первого запуска. Она выполняет четыре шага по порядку:

1. **Публикует конфиг** — тег `chatom-config` копирует `config/chatom.php` в ваше приложение.
2. **Публикует базовые миграции** — тег `chatom-migrations` копирует десять миграций панели по умолчанию в `database/migrations/`.
3. **Спрашивает стратегию первичного ключа** — `uuid7`, `ulid` или `bigint` (см. [Стратегия первичного ключа](#primary-key-strategy)). Выбор записывается в ваш `.env` как `CHATOM_ID_STRATEGY=...` (идемпотентно — существующая строка заменяется на месте, иначе дописывается; если `.env` отсутствует, команда просто подскажет, какую строку добавить).
4. **Прогоняет миграции** — спрашивает `Run migrations now?` (по умолчанию **yes**). Откажитесь, чтобы отложить, и запустите `php artisan migrate` сами, когда будете готовы.

Затем она печатает подсказки следующих шагов для встраивания доменного чата через [панели](/ru/concepts/panels).

### `--force`

```sh
php artisan chatom:install --force
```

Перезаписывает уже опубликованные файлы (конфиг и миграции). Без этого флага существующие файлы остаются нетронутыми.

### Пример сессии

```
   INFO  Installing chatom.

  Published [chatom-config] ............................................ DONE
  Published [chatom-migrations] ........................................ DONE

 ┌ Primary key strategy? ───────────────────────────────────────┐
 │ › ● uuid7                                                     │
 │   ○ ulid                                                      │
 │   ○ bigint                                                    │
 └──────────────────────────────────────────────────────────────┘

   INFO  Using the [uuid7] id strategy by default.

  Set CHATOM_ID_STRATEGY=uuid7 in .env ................................. DONE

 ┌ Run migrations now? ─────────────────────────────────────────┐
 │ Yes                                                          │
 └──────────────────────────────────────────────────────────────┘

   INFO  chatom installed.

  Next steps:
    - Embed a domain chat: php artisan chatom:make-panel <name> --host=App\Models\YourModel
    - Then register the panel and run php artisan chatom:panel:migrations <name>
```

::: tip Миграции также загружаются из пакета
chatom вызывает `loadMigrationsFrom(...)` для собственного каталога миграций в `boot()`, поэтому миграции выполняются, даже если вы их никогда не публиковали. Публикация (то, что делает `chatom:install`) нужна для того, чтобы вы могли их **редактировать** — например, чтобы изменить имена таблиц или столбцов. Повторный запуск `php artisan migrate` после публикации не создаст таблицы дважды, потому что опубликованные файлы заменяют загруженные из пакета по имени.
:::

## Шаг 3 — Сделайте вашего пользователя Chatable (headless-идентичность) {#step-3-make-your-user-chatable-headless-identity}

chatom не владеет аутентификацией или таблицей пользователей. Любая модель, которая должна отправлять или получать сообщения, реализует контракт `Chatom\Contracts\Chatable`:

```php
namespace App\Models;

use Chatom\Contracts\Chatable;
use Illuminate\Foundation\Auth\User as Authenticatable;

final class User extends Authenticatable implements Chatable
{
    public function getChatomId(): string|int
    {
        return $this->getKey();
    }

    public function getChatomName(): string
    {
        return $this->name;
    }

    public function getChatomAvatar(): ?string
    {
        return $this->avatar_url; // or null
    }
}
```

Это и есть весь шов идентичности — три метода. Пользователь, бот или гость — все могут быть `Chatable`.

## Шаг 4 — Разрешение действующего пользователя для REST API

Если вы используете встроенный в chatom REST API, каждый защищённый маршрут проходит через middleware `chatom.user`, который разрешает действующий `Chatable` и сохраняет его в запросе. Неразрешённый актёр на защищённом маршруте — это жёсткий **401** (`{"error": "unauthenticated", ...}`) — слой доступа никогда не проваливается к null-отправителю.

::: code-group

```php [По умолчанию — пользователь гарда]
// No configuration needed.
// AuthUserResolver resolves the acting Chatable from the active
// auth guard whenever the authenticated user implements Chatable.
// (resolveById uses chatom.user.model — see below.)
```

```php [Кастомно — привяжите UserResolver]
namespace App\Chat;

use Chatom\Contracts\Chatable;
use Chatom\Contracts\UserResolver;
use Illuminate\Http\Request;

final class TokenUserResolver implements UserResolver
{
    public function resolveFromRequest(Request $request): ?Chatable
    {
        // e.g. read a bearer token / API key and return your Chatable
        return $request->user(); // when it implements Chatable
    }

    public function resolveById(string|int $id): ?Chatable
    {
        return \App\Models\User::query()->find($id);
    }
}
```

:::

Укажите chatom на ваш resolver через env (читается через `config('chatom.user.resolver')`):

```dotenv
# Custom acting-user resolution (FQCN of your UserResolver)
CHATOM_USER_RESOLVER="App\Chat\TokenUserResolver"

# Chatable model used to resolve an actor by id (defaults to none).
# AuthUserResolver::resolveById() returns null unless this is set.
CHATOM_USER_MODEL="App\Models\User"
```

Когда `CHATOM_USER_RESOLVER` не задан, chatom использует встроенный `AuthUserResolver`, который возвращает аутентифицированного пользователя гарда, если тот реализует `Chatable`.

::: warning Чисто доменное использование / без REST
Если вы вызываете доменные сервисы напрямую (например, `Chatom::messages()->send(...)`) вместо REST API, вы передаёте актёра `Chatable` сами и **никакой** `UserResolver` не нужен — middleware и resolver существуют только для HTTP-слоя доступа.
:::

## Теги публикации

`chatom:install` оборачивает `vendor:publish`. Вы можете запускать теги по отдельности в любой момент:

| Тег | Публикует | Назначение |
| --- | --- | --- |
| `chatom-config` | `config/chatom.php` | `config/chatom.php` |
| `chatom-migrations` | десять миграций панели по умолчанию | `database/migrations/` |

```sh
# Config only
php artisan vendor:publish --tag=chatom-config

# Migrations only
php artisan vendor:publish --tag=chatom-migrations

# Overwrite already-published files
php artisan vendor:publish --tag=chatom-config --force
```

Опубликованные миграции создают таблицы панели по умолчанию: `chatom_channels`, `chatom_members`, `chatom_messages`, `chatom_reactions`, `chatom_attachments`, `chatom_pins`, `chatom_mentions`, `chatom_outbox`, `chatom_webhook_endpoints` и `chatom_webhook_deliveries`. Все имена таблиц настраиваются в `config/chatom.php` под ключом `table_names.*`.

## Стратегия первичного ключа {#primary-key-strategy}

chatom не зашивает тип ключа жёстко — он выбирается во время выполнения из конфига, поэтому каждая [панель](/ru/concepts/panels) может использовать собственный. Установщик спрашивает **стратегию по умолчанию** и записывает её в `CHATOM_ID_STRATEGY`:

| Стратегия | Тип ключа | Примечания |
| --- | --- | --- |
| `uuid7` | строка UUIDv7 | **По умолчанию.** Упорядочена по времени, сортируема, удобна для распределённых систем. |
| `ulid` | строка ULID | Лексикографически сортируемый строковый id. |
| `bigint` | автоинкремент | Классические целочисленные первичные ключи. |

```dotenv
# Default primary-key strategy: uuid7 | ulid | bigint
CHATOM_ID_STRATEGY=uuid7
```

::: warning Выберите до миграции
Стратегия определяет **тип столбца** первичного ключа в схеме, поэтому выбирайте её до запуска миграций. Изменение после того, как таблицы созданы, требует миграции схемы. Если вы пропустите запрос стратегии в установщике или он не сможет записать `.env`, задайте `CHATOM_ID_STRATEGY` сами (или отредактируйте `chatom.ids.default` в опубликованном конфиге) до `php artisan migrate`.
:::

## Проверьте установку

```sh
# Config landed
php artisan config:show chatom

# Tables created
php artisan migrate:status
```

## Дальнейшие шаги

- [Конфигурация](./configuration) — маршруты, драйверы, присутствие, пагинация, вебхуки и полный справочник по конфигу.
- [Быстрый старт](./quick-start) — создайте канал и отправьте своё первое сообщение.
- [Панели](/ru/concepts/panels) — встраивайте изолированные модули чата через `php artisan chatom:make-panel` и `php artisan chatom:panel:migrations`.
- [Справочник REST API](/ru/reference/rest-api) — встроенная HTTP-поверхность и middleware `chatom.user`.
