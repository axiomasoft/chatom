---
type: phase-plan
tags: [chatom, ui-sdk, frontend, headless, vue, react, flutter, widget, theming]
created: 2026-06-30
updated: 2026-06-30
status: draft
---

# Chatom — План фазы «UI / View SDK»

> Самодостаточный документ. Описывает клиентскую часть экосистемы chatom поверх
> уже существующего PHP-ядра (`axioma-studio/chatom`, монорепо `packages/core`).
> Цель — спроектировать слой, который превращает REST + WS + webhook-контракты
> ядра в встраиваемый чат-UI для веб-консьюмеров (FlexCRM первым) и, позже, Flutter.
>
> Образец для подражания и одновременно объект осознанной критики — GetStream
> `stream-chat-react`. Берём сильные паттерны (ComponentContext-override,
> hooks-first, CSS-токены, scoped composition), избегаем слабостей (монолитный
> bundle, отсутствие реального headless-слоя, vendor lock на их backend,
> re-render storm на больших каналах).

---

## 0. Context — зачем нужен UI-SDK

### 0.1 Где мы сейчас

Ядро `chatom` — это **transport-agnostic Laravel-домен чата** (Open-Core, MIT).
Оно даёт:

- доменные сервисы (ChannelService, MessageService, ReadReceiptService, …);
- **REST-поверхность** под префиксом `api/v1/chatom` (см. §6 — карта совпадает с
  реальным `packages/core/routes/api.php`);
- **realtime через контракт `BroadcastDriver`** (private/presence-каналы Echo) —
  ядро не диктует транспорт, но публикует имена каналов и payload событий;
- **webhooks** (transactional outbox) для server-to-server;
- **panel-aware multi-tenancy** (параметр `?panel=`), cursor-пагинацию,
  эфемерные presence/typing с TTL;
- идентификацию актора через `Chatable` + `UserResolver` + middleware `chatom.user`.

Чего у ядра **нет и не должно быть** — никакого фронтенда. Сейчас встроить чат
в продукт = руками писать fetch-обвязку, WS-подписки, оптимистичные апдейты,
вёрстку списка/композера, тему, a11y. Это повторяется в каждом консьюмере.

### 0.2 Что закрывает UI-SDK

UI-SDK — это клиентский слой, который один раз решает «как говорить с ядром» и
«как это рисовать», и переиспользуется всеми веб-консьюмерами экосистемы:

- **`@chatom/client`** — фреймворк-независимый TS-клиент: REST + WS + нормализованный
  стор + оптимистичные апдейты + реконнект. Это «mini stream-chat-js под наше ядро».
- **`@chatom/react` / `@chatom/vue`** — биндинги (хуки/composables + компоненты)
  поверх клиента. Готовый styled-слой + точки кастомизации.
- **виджет-лаунчер и полностраничный чат** из одних и тех же компонентов.

### 0.3 Связь с экосистемой academici

| Консьюмер | Стек | Роль для SDK |
|:---|:---|:---|
| **FlexCRM** | Laravel + Inertia + **Vue 3** | **Вероятный первый реальный консьюмер.** Диктует приоритет Vue-адаптера и SSR-совместимость с Inertia. |
| CoreX / messenger | Laravel | Потребитель ядра; UI может прийти позже (см. OQ ядра про Reverb-fallback). |
| Мобильные клиенты | **Flutter** | Позже. Переиспользует `@chatom/client`-контракт концептуально, но Dart-порт (не общий код). |

> [!warning] Требует проверки
> Точный стек FlexCRM (Inertia adapter, есть ли там уже дизайн-система/Tailwind,
> используется ли Pinia) взят из вводных как «Inertia + Vue 3». Перед стартом
> Vue-адаптера это нужно подтвердить у владельца (см. §9, OQ-UI-1, OQ-UI-7).

---

## 1. Философия

### 1.1 Headless-first, styled-optional, токенизированная тема

Три концентрических кольца, каждое полезно само по себе:

```
┌───────────────────────────────────────────────┐
│  styled-слой  (готовые компоненты + дефолт-тема)│  ← быстрый старт, можно выкинуть
│  ┌─────────────────────────────────────────┐   │
│  │  headless-слой (хуки/composables + slots)│   │  ← логика без вёрстки
│  │  ┌───────────────────────────────────┐   │   │
│  │  │  core (TS-клиент: стор+транспорт) │   │   │  ← без UI, без React/Vue
│  │  └───────────────────────────────────┘   │   │
│  └─────────────────────────────────────────┘   │
└───────────────────────────────────────────────┘
```

- **Логика живёт в core + хуках/composables**, а не в компонентах. Компонент —
  тонкий потребитель контекста (`useMessages()`, `useComposer()`), как в GetStream,
  но с гранулярными селекторами, чтобы избежать их re-render storm.
- **Styled-слой опционален.** Консьюмер с собственной дизайн-системой (FlexCRM)
  может взять только headless и нарисовать своё; консьюмер без дизайнера берёт
  styled и кастомизирует токенами.
- **Тема — дизайн-токены (CSS-переменные)**: палитра, радиусы, типографика,
  spacing; dark/light; per-consumer брендинг. Не CSS-in-JS, не inline.

### 1.2 Что это ЕСТЬ

- Клиентский SDK поверх **публичного контракта ядра** (REST+WS+webhook).
- Источник истины по UX чата: список каналов → канал → сообщения → композер →
  тред → реакции → typing/presence → unread.
- Набор переиспользуемых компонентов с явными точками override.
- Встраиваемый виджет И полностраничный режим из одной кодовой базы.

### 1.3 Что это НЕ ЕСТЬ

- **Не backend.** Никакой бизнес-логики прав, фильтрации контента, дедупликации
  webhook — это ядро. SDK доверяет ответам ядра и только отражает их.
- **Не транспорт-сервер.** SDK — клиент WS, а не Reverb/Soketi. Поднятие
  realtime-сервера — забота консьюмера/ядра.
- **Не аутентификация.** SDK получает токен/credentials извне (от хоста), не
  знает про логин-флоу. Как `stream-chat-react` получает готовый токен.
- **Не дизайн-система.** Дефолт-тема есть, но SDK не навязывает её — он навязывает
  *контракт токенов*, под который консьюмер подставляет свою палитру.
- **Не Filament/админка.** Дашборд оператора — отдельный разговор (§9, OQ-UI-9).

### 1.4 Чем осознанно лучше/проще GetStream

| Аспект | GetStream | chatom UI-SDK |
|:---|:---|:---|
| Headless-слой | Нет отдельного пакета; `Channel`-обёртка обязательна | `@chatom/client` — самостоятельный npm без React/Vue |
| Bundle | ~715 kB min — вторая по размеру зависимость | split-пакеты: core / framework-adapter / styled берутся раздельно |
| Re-render при масштабе | Context на весь стор → FPS-просадки | нормализованный стор + гранулярные селекторы/подписки |
| Override-точки | «find-in-code», 28+ ключей без явного списка | типизированный `ComponentOverrides`, документированный список |
| Backend lock | Жёстко на их API/модель | контракт-адаптер к нашему ядру; модель данных = наша |
| Тема | только цвета/радиусы, нет runtime-переключения через токены | токены + runtime-переключение темы (data-attr / провайдер) |

---

## 2. Стратегия репозиториев

### 2.1 РЕШЕНИЕ: полиглот-монорепо, НЕ отдельные репо на старте

**Решение:** держать клиентский SDK в **том же монорепо**, что и PHP-ядро
(`axioma-studio/chatom-monorepo`), как полиглот-воркспейс. Обоснование (из A3):

- **Атомарные breaking changes.** Контракт ядра (endpoint/resource/event) и
  TS-клиент меняются в одном PR; TypeScript ловит рассинхрон сразу. При
  отдельных репо breaking change в API ⇒ новая версия ⇒ ручная координация всех UI.
- **Синхронизация версий дешёвая** (Changesets для npm, один тег для composer).
- **Шаринг кода и фикстур.** Общие типы (сгенерированные из ресурсов ядра),
  тест-фикстуры, mock-транспорт — один источник.
- **Одна CI-pipeline**, не тянем координационный налог на старте (N фреймворков ≤ 2).

Полирепо — это **будущее расширение** (когда React/Vue/Flutter-адаптеры начнут
жить разными релиз-циклами или их поведут разные команды), а не стартовая позиция.

### 2.2 Имя группы каталогов — рекомендация + альтернативы

Текущее монорепо уже использует `packages/` для PHP (`packages/core`). Если
сложить туда же JS — каша из языков в одной папке. Нужна отдельная группа.

**Рекомендация: `clients/`** — семантически точная для «клиентов чат-ядра»,
читается без объяснений, не конфликтует с `packages/` (PHP-домен).

```
chatom-monorepo/
├─ packages/              # PHP composer-пакеты (как сейчас)
│  └─ core/               # axioma-studio/chatom (ядро)
├─ clients/               # ← НОВОЕ: JS/TS клиентский SDK
│  ├─ client/             # @chatom/client      (framework-agnostic core)
│  ├─ react/              # @chatom/react       (React adapter + styled)
│  ├─ vue/                # @chatom/vue         (Vue 3 adapter + styled)  ← приоритет
│  ├─ widget/             # @chatom/widget      (embeddable launcher, см. §5)
│  └─ flutter/            # позже — Dart-порт (не npm, отдельный pub-пакет)
├─ apps/                  # demo/playground (НЕ публикуются)
│  ├─ playground-vue/
│  └─ playground-react/
├─ package.json          # npm workspaces (реализовано на npm, не pnpm) — рядом с composer.json в корне
├─ turbo.json            # build cache (опц., но рекомендовано)
├─ .changeset/           # версии npm
└─ composer.json         # корневой PHP-воркспейс (как сейчас)
```

**Альтернативы (отвергнуты на старте, фиксируем для протокола):**

| Вариант | За | Против |
|:---|:---|:---|
| `sdks/*` | Точно отражает «SDK» | «sdk» собирательно; `clients/` конкретнее про роль |
| `packages/js-*` (префикс) | Всё в одной папке, легко `find packages/js-*` | Смешение языков, длинные имена; npm-имя всё равно без префикса |
| `js/*` | Коротко | Слишком общо, не про чат-клиент |

> Рекомендация — `clients/`. Финальное имя — за владельцем (§9, OQ-UI-2).

### 2.3 Naming npm-пакетов

- `clients/client`  → `@chatom/client`   (ядро SDK; тяжёлый, долгоживущий)
- `clients/react`   → `@chatom/react`     (идиоматично — все понимают «адаптер»)
- `clients/vue`     → `@chatom/vue`
- `clients/widget`  → `@chatom/widget`
- (опц.) `clients/types` → `@chatom/types` (если выносим shared-типы отдельно)

> [!note] Требует проверки
> npm-scope `@chatom` должен быть свободен/принадлежать организации. Если занят —
> fallback `@axioma-studio/chatom-*` (консистентно с composer-vendor
> `axioma-studio/chatom`). Проверить до первого `npm publish` (§9, OQ-UI-2).

### 2.4 Путь к будущему выносу в отдельные репо

Монорепо структурируем так, чтобы пакет вынимался целиком (без вложенных
workspace-зависимостей вида `clients/shared → clients/react`):

```bash
# когда @chatom/react заживёт своим циклом:
git subtree split --prefix=clients/react -b export-react
git push git@github.com:axioma-studio/chatom-react.git export-react:main
# в монорепо заменить workspace-зависимость на npm-версию
```

CI-скрипты публикации (`tooling/scripts/`) готовим заранее, чтобы extract был
механическим.

---

## 3. Архитектурные слои

### 3.1 `@chatom/client` — framework-agnostic TS-клиент

**Ответственность:** транспорт (REST+WS) + нормализованный стор + оптимистичные
апдейты + реконнект/синк. **Ноль зависимостей от React/Vue.** Должен работать в
vanilla JS, и концептуально служить эталоном для Flutter-порта.

#### 3.1.1 Транспорт-адаптер (anti-lock-in)

Как и у ядра (Driver Pattern), клиент не хардкодит транспорт — он принимает
адаптер. Это позволяет: подменить fetch на свой HTTP-клиент консьюмера; подменить
WS на их Echo-инстанс; мокать в тестах.

```ts
interface ChatomTransport {
  // REST
  request<T>(method: HttpMethod, path: string, opts?: RequestOpts): Promise<T>;
  // Realtime (private/presence каналы ядра)
  subscribeChannel(channelId: string, on: (e: RealtimeEvent) => void): Unsubscribe;
  subscribeUser(userId: string, on: (e: RealtimeEvent) => void): Unsubscribe;
  subscribePresence(channelId: string, on: (e: PresenceEvent) => void): Unsubscribe;
  connectionState(): 'connecting' | 'open' | 'closed';
}
```

Поставляем две реализации: `RestTransport` (fetch) и `EchoTransport` (обёртка над
laravel-echo + Reverb/Pusher). Консьюмер с уже настроенным Echo (FlexCRM)
передаёт свой инстанс.

#### 3.1.2 Нормализованный стор + селекторы

Против re-render storm GetStream — нормализованное хранилище и гранулярные
подписки (паттерн из A2):

```ts
type NormalizedState = {
  channels:   Record<ChannelId, Channel>;
  channelIds: ChannelId[];                       // порядок списка
  messages:   Record<MessageId, Message>;
  messageIds: Record<ChannelId, MessageId[]>;    // порядок в канале
  members:    Record<ChannelId, Record<UserId, Member>>;
  typing:     Record<ChannelId, UserId[]>;        // эфемерное, TTL
  presence:   Record<ChannelId, UserId[]>;        // online в канале
  unread:     Record<ChannelId, number>;
  cursors:    Record<ChannelId, { next: string | null }>;
  outbox:     OutboxEntry[];                       // оптимистичные/queued
  connection: ConnectionState;
};
```

Селекторы (`selectChannelMessages(channelId)`, `selectUnread(channelId)`,
`selectTyping(channelId)`) — точка подписки фреймворк-адаптеров. Бэкенд стора
внутренне может быть на маленьком reactive-ядре (zustand-подобный/собственный
emitter) — деталь реализации, не часть публичного API.

#### 3.1.3 Маппинг на API ядра (cursor, presence/typing, auth)

- **Cursor-пагинация** (ядро — cursor-only): клиент хранит `cursors[channelId].next`,
  `loadMore()` шлёт `?cursor=&limit=`, мёржит без дублей по серверному id.
- **Presence/typing** — эфемерные, приходят по presence-каналу; в сторе с TTL,
  авто-истечение. `heartbeat()` шлётся таймером (TTL ядра 30s).
- **Auth** — клиент получает извне `getToken()`/готовый `Authorization`-заголовок;
  не знает про `Chatable`/`UserResolver` (это серверный контракт). Передаёт
  `?panel=` если консьюмер мультитенантный.
- **Идемпотентность отправки** — `client_message_id` (есть в MessageResource ядра):
  клиент генерит его для оптимистичной записи, ядро возвращает тот же → reconcile.

#### 3.1.4 Публичный фасад клиента

```ts
const chat = createChatomClient({ transport, getToken, panel });
await chat.connect(userId);
const ch = chat.channel(channelId);
await ch.watch();                 // загрузить + подписаться
await ch.sendMessage({ body });   // оптимистично + reconcile
ch.on('message.created', cb);
chat.channels.query({ filter, limit });
```

> [!warning] Требует проверки
> Точная схема WS-payload (имена полей в событии `message.created` на проводе)
> и формат авторизации broadcast-каналов берётся из A5: `chatom.channel.{id}`,
> `chatom.user.{id}`, presence-версии. Авторизация private/presence идёт через
> `routes/channels.php` **приложения-консьюмера**, а не ядра. Это нужно
> зафиксировать в доках SDK как требование к консьюмеру (см. §6, gap-таблица).

### 3.2 `@chatom/react` — React UI-SDK

Компонентная таксономия — адаптация дерева GetStream (A1), упрощённая до нужного.
Контейнеры (логика+провайдеры) отделены от презентационных компонентов.

```
Chat                — корневой провайдер (client, тема, i18n)
└─ ChannelList      — список каналов (фильтр/сорт, setActiveChannel)
   └─ ChannelPreview — элемент списка (override-точка)
└─ Channel          — провайдер состояния+экшенов одного канала (НЕ рисует UI)
   └─ Window        — layout верхней части
      ├─ ChannelHeader
      ├─ MessageList            — DOM-список (+ виртуализация для длинных)
      │   └─ Message            — обёртка логики
      │       ├─ MessageBubble  — пузырь (override-точка)
      │       ├─ MessageText    — renderText pipeline (markdown/mentions)
      │       ├─ MessageStatus  — sending/sent/delivered/read
      │       ├─ Reactions / ReactionSelector
      │       ├─ MessageActions — меню (edit/delete/pin/reply/react)
      │       └─ Timestamp / EditedIndicator / QuotedMessage
      ├─ TypingIndicator
      └─ MessageInput (Composer) — текст, вложения, mention-автокомплит, send
   └─ Thread        — панель ответов (переиспользует MessageList+Composer)
└─ Avatar / Badge / Modal / EmptyState / Loading   — примитивы
```

**Контексты (3-4 уровня, как A1, но с гранулярными хуками):**

| Контекст | Хук | Что отдаёт |
|:---|:---|:---|
| ChatContext | `useChatContext()` | client, activeChannel, тема, i18n |
| ChannelStateContext | `useChannelState()` | сообщения, члены, unread, typing, cursors |
| ChannelActionContext | `useChannelActions()` | send/edit/delete/markRead/openThread/loadMore |
| MessageContext | `useMessage()` | текущее сообщение, ownership, его handlers |
| ComponentContext | `useComponents()` | реестр override-компонентов |
| TranslationContext | `useTranslation()` | t(), локаль, date-format |

Гранулярные хуки-селекторы вместо «весь стор»: `useMessages(channelId)`,
`useTyping(channelId)`, `useUnread(channelId)` — подписка только на нужный срез.

### 3.3 `@chatom/vue` — Vue 3 UI-SDK (приоритет экосистемы)

**Те же абстракции, идиоматичный Vue.** Контексты → `provide/inject` +
composables; компоненты → SFC; slots Vue вместо render-props.

```
<ChatomChat :client="client">        ← provide(chatomKey)
  <ChannelList />                     ← useChannels()
  <Channel :channel-id="id">          ← provide(channelKey)
    <ChannelWindow>
      <ChannelHeader />
      <MessageList />                 ← useMessages(id) (computed/ref)
      <TypingIndicator />
      <MessageInput />                ← useComposer(id)
    </ChannelWindow>
    <MessageThread />
  </Channel>
</ChatomChat>
```

Composables — зеркало React-хуков: `useChatomClient()`, `useChannelState()`,
`useChannelActions()`, `useMessage()`, `useComposer()`, `useComponents()`,
`useTranslation()`. Override-компоненты — через `provide` реестра + Vue
`<component :is="...">`, либо named slots на ключевых местах
(`#message`, `#composer`, `#channel-preview`).

> Vue и React адаптеры обязаны быть **тонкими**: вся логика — в `@chatom/client`.
> Адаптер только мостит реактивность фреймворка к селекторам стора и предоставляет
> компоненты/тему. Это гарантирует паритет фич между фреймворками.

### 3.4 Flutter — позже

Не входит в первые фазы. Принцип: **переиспользуем контракт, не код.** Dart-порт
повторяет архитектуру `@chatom/client` (транспорт-адаптер, нормализованный стор,
оптимистичные апдейты), но это отдельная кодовая база в `clients/flutter` (pub),
не общий TS. Стартует после стабилизации REST/WS-контракта (после v0.4-v0.5 UI).

---

## 4. Модель кастомизации

Четыре механизма, по возрастанию глубины вмешательства (паттерны из A2):

### 4.1 Component-override (инъекция кастомных компонентов)

Главный способ. Типизированный реестр + scoped-провайдер (`WithComponents`-аналог),
override **мёржатся слоями**, не заменяют целиком:

```ts
// React
type ComponentOverrides = {
  MessageBubble?: ComponentType<MessageBubbleProps>;
  MessageActions?: ComponentType<MessageActionsProps>;
  Avatar?: ComponentType<AvatarProps>;
  ChannelPreview?: ComponentType<ChannelPreviewProps>;
  Composer?: ComponentType<ComposerProps>;
  // ... ЯВНЫЙ документированный список (анти-паттерн GetStream "find-in-code")
};

<WithComponents overrides={{ Avatar: MyAvatar }}>
  <MessageList />          {/* видит MyAvatar, остальное — дефолт */}
  <WithComponents overrides={{ Composer: ThreadComposer }}>
    <Thread />            {/* свой композер только в треде */}
  </WithComponents>
</WithComponents>
```

Vue — тот же реестр через provide + slots на тех же точках. **Правило:** override
читают данные из контекста/composable (hooks-first), а не из props — стабильнее.
**Правило:** override-реестр только для замены компонентов, не для прокидывания
данных (отделяем от props ясно — урок A2).

### 4.2 Headless хуки/composables

Полный обход вёрстки. Консьюмер берёт только логику и рисует своё:

```ts
const { messages, loadMore, hasMore } = useMessages(channelId);
const { send, draft, setDraft, attachments } = useComposer(channelId);
const { typing } = useTyping(channelId);
// → собственный JSX/SFC, ноль наших компонентов
```

Это путь FlexCRM, если у них своя дизайн-система.

### 4.3 Slots / render-props

Промежуточный уровень — подменить кусок внутри нашего компонента:

```tsx
// React render-prop
<MessageList renderMessage={(m) => <MyRow key={m.id} message={m} />} />
<MessageList renderText={(text, m) => myMarkdown(text)} />
```
```vue
<!-- Vue named slot -->
<MessageList>
  <template #message="{ message }"><MyRow :message="message" /></template>
</MessageList>
```

renderText (markdown/mentions/ссылки) держим отдельным pipeline от renderMessage
(layout списка) — разделение из A1.

### 4.4 Тема через CSS-переменные / дизайн-токены

Три слоя токенов (DTCG-подход из A4):

```css
/* 1. Primitives — сырые значения */
:root {
  --chatom-color-primary-500: #0ea5e9;
  --chatom-space-2: 8px; --chatom-space-4: 16px;
  --chatom-radius-md: 8px; --chatom-radius-lg: 12px;
  --chatom-font-sans: Inter, system-ui, sans-serif;
}
/* 2. Semantic — зависят от контекста/режима */
:root {
  --chatom-bg: #fff;
  --chatom-bubble-mine-bg: var(--chatom-color-primary-500);
  --chatom-bubble-other-bg: #eef2f7;
  --chatom-input-bg: #fff;
  --chatom-focus-ring: var(--chatom-color-primary-500);
}
@media (prefers-color-scheme: dark) { :root { /* dark override */ } }
/* 3. Brand — per-consumer */
[data-chatom-brand="flexcrm"] { --chatom-color-primary-500: #7c3aed; }
```

Импорт через CSS cascade layers (анти-specificity-war, из A2):

```css
@layer chatom, chatom-overrides;
@import "@chatom/react/styles.css" layer(chatom);
@layer chatom-overrides { .chatom { --chatom-color-primary-500: #7c3aed; } }
```

- **dark/light** — base через `prefers-color-scheme` + override через
  `data-chatom-theme="dark"` (runtime-переключение, чего нет у GetStream).
- **layout-only stylesheet** (`styles.layout.css`) — только структура, без цветов,
  для консьюмеров с полностью своей дизайн-системой.
- **per-consumer тема** — через `[data-chatom-brand]` или провайдер темы.

> Опционально поверх CSS-переменных — типизированный TS-объект токенов
> (`lightTheme`/`darkTheme`) для программной генерации/валидации (идея A2). Это
> nice-to-have, не блокер MVP (§9, OQ-UI-5).

---

## 5. Встраиваемость

### 5.1 Два режима из одних компонентов

Критичный принцип A4 — **одна кодовая база, разные оболочки (Shell)**:

```
ChatomCore (client: стор+транспорт)
  └─ ChatUI (MessageList / Composer / ChannelList / Header — не знают о режиме)
       ├─ PopupShell  — fixed-позиция, bubble-лаунчер, попап (виджет)
       ├─ PageShell   — full-screen, роут /chat, /chat/:channelId
       └─ DrawerShell — боковая панель / мобильный режим
```

- **Виджет-лаунчер:** плавающая иконка → клик → попап со списком каналов → выбор
  канала → лента+композер (паттерн ВК/Intercom/Crisp). Лаунчер — `<button
  aria-haspopup="dialog" aria-expanded>`, попап — focus-trap dialog.
- **Полностраничный чат:** те же `ChannelList` + `Channel` + `MessageList` +
  `Composer`, обёрнутые в `PageShell` на роутах `/chat` и `/chat/:channelId`.
- **Адаптивность:** Popup на desktop, Page/Drawer на мобильном (или выбор
  консьюмера).

### 5.2 Способ доставки виджета — рекомендация + trade-off

| Подход | Сценарий | Trade-off |
|:---|:---|:---|
| **npm-компонент** (`@chatom/vue`/`react`) | Внутри своих app экосистемы (FlexCRM) | + нативная интеграция, прямой доступ к state/routing, лучший DX; − конфликты зависимостей, нужен toolchain |
| **iframe + script** | Публичный виджет на чужих сайтах | + max-изоляция CSS/JS, свой домен/куки, безопасность; − «чужеродность», сложнее синк с хостом |
| **Web Component (Shadow DOM)** | Фреймворк-агностик на своих сайтах | + стандартный API, CSS-изоляция, без npm; − полифиллы, всё равно нужен build |

**Рекомендация (двухфазная):**

1. **Сначала npm-компонент** (`@chatom/vue` первым) — потому что **первый консьюмер
   FlexCRM нативно интегрирует**, ему iframe не нужен и вреден (теряет SSR/роутинг).
2. **Web Component-обёртка** (`@chatom/widget`) — для встраивания на свои
   сайты/лендинги без сборки, с Shadow DOM для изоляции стилей. Внутри —
   тот же `@chatom/client` + styled-слой.
3. **iframe** — отложить до сценария «публичный виджет на чужих доменах»
   (если он вообще появится; для внутренней экосистемы не нужен). Тогда —
   Chatwoot-паттерн: SDK-скрипт на хосте + Vue-SPA внутри iframe + postMessage-мост.

> [!note] Требует проверки / открытый вопрос
> Нужен ли вообще публичный (на чужих доменах) виджет, или встраивание только в
> свои app экосистемы? От этого зависит, делать ли iframe-канал вообще
> (§9, OQ-UI-3). По умолчанию закладываемся на npm + Web Component, iframe — позже.

### 5.3 Cross-cutting требования

- **A11y** (чек-лист A4): лаунчер `aria-haspopup="dialog"`/`aria-expanded`,
  попап `role="dialog" aria-modal` + focus-trap (Tab/Shift+Tab по кругу) + Esc;
  лента `aria-live="polite"`; композер с `<label>`; видимый focus-ring; возврат
  фокуса на лаунчер при закрытии.
- **i18n / RTL:** провайдер локали (en/ru минимум; ar для RTL — позже), CSS logical
  properties (`margin-inline-start`, `text-align: start`) вместо left/right;
  `dir="rtl"` на корне; смешанный контент (email/id) — `dir="ltr"` спанами.
- **Виртуализация:** длинные истории (100+) — `react-virtuoso` / TanStack Virtual
  (React), `vue-virtual-scroller` / TanStack Virtual (Vue); ключ по `message.id`,
  не по индексу; `overscan` 5-10; избегать вертикальных margin на строке.
- **Оптимистичные апдейты** (flow A4): `client_message_id` → локальная запись
  `status: 'queued'` → мгновенно в UI → (опц.) IndexedDB outbox → отправка → ack
  ядра возвращает серверный id и canonical-таймстемп → reconcile/dedup.
- **WS-реконнект:** exponential backoff (1→2→4→8s, max 30s); на reconnect —
  delta-sync (`?cursor=`/`since`), дедуп по серверному id, replay outbox.
- **Bundle-size:** code-splitting — виджет в отдельный chunk, `lazy()`/`defineAsyncComponent`,
  монтаж только при первом открытии; granular ESM-экспорты (tree-shaking);
  раздельные пакеты core/adapter/styled.
- **SSR:** chat-UI монтируется client-side (WS требует браузера). Для
  **Inertia/FlexCRM** компонент рендерит shell на сервере, клиент гидрирует и
  подключает WS в `onMounted`/`useEffect`. Аналог Next.js `'use client'`.

> [!warning] Требует проверки
> SSR-совместимость с Inertia (как именно FlexCRM рендерит страницы, есть ли
> island/lazy-hydration) — уточнить до Vue-фазы (§9, OQ-UI-7).

---

## 6. Привязка к API ядра

### 6.1 Карта «UI-фича → endpoint / event / resource»

Endpoint-карта совпадает с реальным `packages/core/routes/api.php`
(префикс `api/v1/chatom`).

| UI-фича | REST endpoint | Realtime event | Resource |
|:---|:---|:---|:---|
| Список каналов | `GET /channels` (cursor,limit,panel,type,include_archived) | — | ChannelResource[] |
| Создать канал | `POST /channels` | — | ChannelResource (201) |
| Открыть/обновить канал | `GET /channels/{id}` · `PATCH /channels/{id}` | — | ChannelResource |
| Архив/разархив | `POST /channels/{id}/archive`·`/unarchive` | — | ChannelResource |
| История сообщений | `GET /channels/{id}/messages` (cursor,limit) | — | MessageResource[] |
| Отправить сообщение | `POST /channels/{id}/messages` | `message.created` (private `chatom.channel.{id}`) | MessageResource (201) |
| Редактировать | `PATCH /messages/{id}` | (нет broadcast по A5) | MessageResource |
| Удалить | `DELETE /messages/{id}` | (нет broadcast по A5) | 204 |
| Реакции | `POST`·`DELETE /messages/{id}/reactions` | (нет broadcast по A5) | ReactionResource (201)/204 |
| Участники | `POST /channels/{id}/members` · `DELETE …/{member}` | — | MemberResource (201)/204 |
| Прочитано / unread | `POST /channels/{id}/read` · `GET /channels/{id}/unread` | — | `{channel_id, unread_count}` |
| Typing | `POST /channels/{id}/typing/start`·`/stop` | `typing.started`/`typing.stopped` (presence `chatom.channel.{id}`) | 204 |
| Presence | `POST /presence/heartbeat` · `GET /channels/{id}/online` | (presence-канал) | 204 / `{channel_id, online:[]}` |

**Контексты на стороне SDK:**
- курсор хранится в сторе per-channel; `limit` дефолт 50 (конфиг ядра).
- `?panel=` пробрасывается во все запросы, если консьюмер мультитенантный.
- авторизация: middleware `chatom.user` ⇒ 401; policy ⇒ 403; валидация ⇒ 422
  (SDK мапит на типизированные ошибки и UI-состояния).

### 6.2 Пробелы API → «нужна доработка ядра»

Помечаю как **открытые к ядру**, не выдумывая, что их уже закрыли:

| Фича UI | Что есть | Пробел / нужна доработка ядра |
|:---|:---|:---|
| Live-обновление при **edit/delete/reaction** | REST есть; webhooks есть | **Broadcast этих событий не подтверждён** (A5: «нет, или custom в panel»). Без него у других клиентов edit/delete/reaction не появятся live — придётся поллить или принимать рассинхрон. **Нужна доработка ядра**: broadcast `message.updated`/`message.deleted`/`reaction.added`/`reaction.removed` на private-канал. (Требует проверки в актуальном коде.) |
| **Read receipts live** | `POST /read`, `GET /unread` | Нет broadcast `message.read`/изменения unread → счётчики на других устройствах не обновляются live. **Нужна доработка ядра** (broadcast read) ИЛИ принять «обновление по реконнекту/поллингу». |
| **Авторизация WS-каналов** | имена каналов публикуются ядром | Авторизация private/presence — в `routes/channels.php` **консьюмера**, ядро её не даёт. SDK документирует это как требование к консьюмеру; **ядро могло бы поставлять channel-authorization-роуты/стабы** (доработка ядра, опц.). |
| **Treads / parent_id** | `parent_id`/`reply_to_id` в MessageResource | Полноценные треды (reply_count, отдельная лента треда) — OQ-OSS-2 ядра «threads ядро или add-on?». UI-Thread-компонент закладываем, но фича зависит от решения ядра. |
| **Attachments upload** | модель Attachment, StorageDriver (roadmap v0.4) | На момент плана upload-endpoint в REST-карте A5 **не виден**. Композеру нужен upload-flow (chunked/resumable). **Требует проверки**: есть ли `POST …/attachments`; если нет — **нужна доработка ядра**. |
| **Search** | DatabaseSearchDriver (roadmap v0.5) | Поиск по сообщениям в REST-карте не виден. UI Search-компонент — после появления endpoint. **Требует проверки/доработки ядра.** |
| **Pins** | модель Pin, pin/unpin (roadmap v0.5) | Pin/unpin endpoint в карте A5 не виден. Pin-индикатор в UI — после endpoint. **Требует проверки.** |
| **Mentions** | ParseMentions pipe, mentions[] | Автокомплит @-упоминаний в композере требует endpoint поиска участников/юзеров. В карте A5 нет. **Требует проверки/доработки ядра.** |

> Эти пункты — вход для синхронизации с владельцем ядра. Поскольку UI и ядро в
> одном монорепо, недостающие broadcast/endpoint добавляются атомарно (см. §2.1).

---

## 7. Структура каталогов SDK

Папка-на-компонент (как GetStream A1, упрощённо). Каждый компонент: сам компонент +
типы + хуки/composables (если сложный) + стили-токены + тесты рядом.

```
clients/
├─ client/                                   # @chatom/client (no React/Vue)
│  ├─ src/
│  │  ├─ transport/                           # ChatomTransport, RestTransport, EchoTransport
│  │  ├─ store/                               # NormalizedState, reducers, selectors
│  │  ├─ optimistic/                          # outbox, reconcile, client_message_id
│  │  ├─ realtime/                            # reconnect (backoff), delta-sync
│  │  ├─ resources/                           # типы Channel/Message/Member/Reaction (зеркало ядра)
│  │  ├─ errors.ts                            # 401/403/404/422 → типизированные ошибки
│  │  ├─ createChatomClient.ts
│  │  └─ index.ts
│  ├─ __tests__/                              # mock-transport, unit
│  ├─ package.json  tsconfig.json
│  └─ dist/
│
├─ react/                                     # @chatom/react
│  ├─ src/
│  │  ├─ context/                             # ChatContext, ChannelState/Action, MessageContext, ComponentContext, TranslationContext
│  │  ├─ hooks/                               # useMessages, useComposer, useTyping, useUnread, useChannels, useComponents
│  │  ├─ components/
│  │  │  ├─ Chat/                 { Chat.tsx, types.ts, __tests__/ }
│  │  │  ├─ ChannelList/          { ChannelList.tsx, ChannelPreview.tsx, hooks/, styling/, __tests__/ }
│  │  │  ├─ Channel/              { Channel.tsx, Window.tsx, ChannelHeader.tsx, __tests__/ }
│  │  │  ├─ MessageList/          { MessageList.tsx, VirtualizedMessageList.tsx, renderMessages.tsx, hooks/, __tests__/ }
│  │  │  ├─ Message/              { Message.tsx, MessageBubble.tsx, MessageText.tsx, MessageStatus.tsx, MessageActions.tsx, renderText/, hooks/, __tests__/ }
│  │  │  ├─ Reactions/            { Reactions.tsx, ReactionSelector.tsx, __tests__/ }
│  │  │  ├─ MessageInput/         { MessageInput.tsx, AttachmentPreview.tsx, MentionAutocomplete.tsx, hooks/, __tests__/ }
│  │  │  ├─ Thread/               { Thread.tsx, __tests__/ }
│  │  │  ├─ TypingIndicator/  Avatar/  Badge/  Modal/  EmptyState/  Loading/
│  │  ├─ shells/                              # PopupShell, PageShell, DrawerShell
│  │  ├─ theme/                               # ThemeProvider, tokens.ts (опц.)
│  │  ├─ styles/                              # primitives.css, semantic.css, layout.css, dark.css
│  │  ├─ i18n/                                # en.json, ru.json, Translator
│  │  └─ index.ts
│  └─ package.json  tsconfig.json
│
├─ vue/                                       # @chatom/vue (зеркало react, SFC + composables)
│  ├─ src/
│  │  ├─ provide/                             # chatomKey, channelKey, componentsKey (inject keys)
│  │  ├─ composables/                         # useChatomClient, useChannelState, useChannelActions, useMessages, useComposer, useComponents, useTranslation
│  │  ├─ components/                          # *.vue — та же таксономия (ChatomChat, ChannelList, Channel, MessageList, Message, MessageInput, MessageThread, ...)
│  │  ├─ shells/   theme/   styles/   i18n/
│  │  └─ index.ts
│  └─ package.json  tsconfig.json
│
├─ widget/                                    # @chatom/widget — Web Component обёртка
│  ├─ src/  { chatom-widget.ts (custom element + Shadow DOM), bootstrap.ts }
│  └─ package.json
│
└─ flutter/                                   # позже — Dart-порт (pub), не TS
   └─ (lib/, pubspec.yaml)

apps/
├─ playground-vue/                            # demo Inertia-подобный стенд
└─ playground-react/

package.json (npm workspaces)   turbo.json   .changeset/   composer.json (корень, как сейчас)
```

---

## 8. Роадмап фаз

> Версии UI-SDK независимы от версий ядра (Changesets, per-package SemVer). Привязка
> к зрелости ядра отмечена в колонке «нужно от ядра».

### v0.1 — `@chatom/client` + минимум React (tracer bullet)

**Цель:** end-to-end вертикаль «подключиться → список → канал → отправить → live-приём»
на одном фреймворке.

- `@chatom/client`: RestTransport + EchoTransport, нормализованный стор, селекторы,
  `channels.query`, `channel.watch/sendMessage`, оптимистичная отправка + reconcile,
  cursor `loadMore`, reconnect-backoff.
- `@chatom/react`: Chat, ChannelList, Channel, MessageList, Message, MessageInput
  (минимальный styled), хуки `useMessages/useComposer/useChannels`.
- Нужно от ядра: `message.created` broadcast (есть по A5).
- **Критерии приёмки:** в playground-react можно увидеть список каналов, открыть
  канал, отправить сообщение (мгновенно оптимистично), получить чужое сообщение
  live; reconnect восстанавливает ленту без дублей.
- **Тесты:** unit на стор/reconcile/cursor (mock-transport); component-tests
  (Testing Library) на MessageList/Composer; 1 Playwright e2e «отправил → увидел».

### v0.2 — Виджет + полностраничный режим (React)

- shells: PopupShell (лаунчер→попап) + PageShell (`/chat`, `/chat/:id`); один
  набор компонентов в обоих.
- a11y: focus-trap, aria-live, Esc, возврат фокуса; виртуализация MessageList.
- typing/presence/unread в UI (heartbeat-таймер, TTL в сторе).
- **Критерии:** виджет открывается/закрывается с клавиатуры; full-page и попап
  показывают одну и ту же ленту; индикатор печати и счётчик непрочитанных живые.
- **Тесты:** a11y-проверки (axe в component-tests); Playwright: открытие виджета,
  переход на full-page, отправка из обоих.

### v0.3 — Темы и кастомизация

- токены (primitives/semantic/brand), cascade layers, dark/light + runtime-переключение,
  layout-only stylesheet; ComponentOverrides + WithComponents; renderMessage/renderText.
- **Критерии:** консьюмер меняет палитру и радиусы только CSS-переменными;
  подменяет MessageBubble и Avatar через overrides без форка; dark/light
  переключается в рантайме.
- **Тесты:** snapshot/visual на дефолт-тему и брендированную; тест, что override
  компонента реально рендерится.

### v0.4 — `@chatom/vue` (приоритет экосистемы)

- паритет фич v0.1-v0.3 на composables + SFC; интеграция с Inertia/SSR-гидрацией;
  стенд playground-vue ≈ FlexCRM.
- Web Component `@chatom/widget` поверх vue/styled (Shadow DOM).
- **Критерии:** в playground-vue (Inertia-подобном) работает full-page и виджет;
  Vue-overrides и тема работают идентично React; SSR-shell гидрируется без ошибок.
- **Тесты:** component-tests (Vue Testing Library); Playwright e2e на Vue-стенде.

### v0.5 — Богатые сообщения (зависит от ядра)

- реакции live, треды, attachments-upload (composer flow), mentions-автокомплит,
  pins, search — **по мере появления endpoint/broadcast в ядре** (см. §6.2).
- **Критерии:** каждая фича включается только когда соответствующий контракт ядра
  готов; деградирует gracefully, если endpoint отсутствует (feature-detect).

### v1.0 — Стабилизация

- зафиксированный публичный API (хуки/composables/компоненты/токены/типы);
  i18n (en/ru, RTL-готовность); bundle-budget на core/adapter/styled;
  полная Playwright-матрица (виджет+full-page × React+Vue); VitePress-доки SDK,
  примеры интеграции; публикация в npm.
- **Критерии:** покрытие component+e2e на ключевые сценарии; bundle в бюджете;
  доки quick-start ≤ 60s; semver-стабильный API.

### Flutter — после v1.0 веба

Dart-порт контракта `@chatom/client`; стартует, когда REST/WS-контракт стабилен.

### Тестовая стратегия (сквозная)

- **Unit** (Vitest): стор, reconcile, cursor-merge, backoff, селекторы — на mock-transport.
- **Component-tests** (Testing Library React/Vue): рендер компонентов, override,
  слоты, a11y (axe).
- **E2E** (Playwright — в проекте есть скилл `playwright-e2e`): полные сценарии в
  playground-app; storageState-логин, data-testid, изоляция данных между прогонами;
  матрица виджет/full-page × React/Vue в CI.
- **Контракт-тесты к ядру:** мок-сервер по REST-карте §6 (или реальное ядро в
  Docker) — проверяем, что клиент корректно мапит endpoint/resource/event.

---

## 9. Открытые вопросы владельцу

> [!important] Решено владельцем (2026-06-30)
> - **OQ-UI-1 → Vue-first.** Первый реальный консьюмер — FlexCRM (Inertia + Vue3),
>   поэтому первый собранный SDK — Vue; архитектура GetStream-React (A1) остаётся
>   эталоном-чертёжом, но не первым релизом. React — после Vue.
> - **OQ-UI-2 → `clients/` + npm-scope `@chatom/*`** (fallback `@axioma-studio/*`).
> - **OQ-UI-3 / OQ-UI-4 → npm-компонент первым** (FlexCRM подключает нативно),
>   затем **Web Component (Shadow DOM)** для встраивания в чужие приложения;
>   **iframe отложить** (делать только если появится сценарий чужих доменов).
>
> [!tip] Два core-пробела из OQ уже ЗАКРЫТЫ бэкендом (юниты F1–F4, июнь 2026)
> - **OQ-UI-8 (live-рассинхрон) — РЕШЕНО.** Ядро теперь броадкастит ВСЕ мутации
>   (`message.updated/deleted`, `reaction.added/removed`, `member.added/removed`,
>   `message.read`) через `Broadcasting/BroadcastDomainEvents`, после коммита,
>   panel-aware. UI получает живые апдейты, поллинг не нужен.
> - **OQ-UI-10 (нет endpoints) — РЕШЕНО.** В ядре теперь есть REST для
>   **attachments-upload** (`POST channels/{id}/attachments`), **search**
>   (`GET channels/{id}/search`), **mentions-inbox** (`GET /mentions`) и
>   **pins** (`POST/DELETE messages/{id}/pin`, `GET channels/{id}/pins`).
>   Mentions теперь персистятся (пайп `PersistMentions`). v0.5-фичи больше не
>   гейтятся ядром.
>
> Остаются открытыми (нужна проверка стека FlexCRM, не блокируют старт):
> OQ-UI-5 (дизайн-токены), OQ-UI-6 (стор), OQ-UI-7 (SSR/Inertia), OQ-UI-9 (дашборд).

| # | Вопрос | Почему важно | Дефолт (если не ответят) |
|:---|:---|:---|:---|
| **OQ-UI-1** | **React-first или Vue-first?** Роадмап выше делает tracer-bullet на React (v0.1-0.3), Vue в v0.4. Но первый реальный консьюмер — FlexCRM (Vue). | Меняет порядок фаз; возможно Vue-first рациональнее (раньше пользу экосистеме). | React-first для отработки паттернов на «эталоне» A1, затем Vue. **Требует решения.** |
| **OQ-UI-2** | **Имя группы каталогов и npm-scope.** `clients/` (рек.) vs `sdks/` vs `packages/js-*`; scope `@chatom` свободен? | Имена в импортах, доках, CI — менять дорого позже. | `clients/` + `@chatom/*`; fallback scope `@axioma-studio/*`. |
| **OQ-UI-3** | **Нужен ли публичный (на чужих доменах) виджет?** От этого — делать ли iframe-канал вообще. | Iframe — большой объём работы (postMessage-мост, отдельная SPA). | Только npm + Web Component для своих app; iframe отложить. |
| **OQ-UI-4** | **Web Component vs только npm для встраивания.** Делать ли `@chatom/widget` (Shadow DOM) сразу в v0.2-0.4 или позже? | Доп. пакет и тестовая поверхность. | Web Component в v0.4 поверх Vue; npm — основной канал. |
| **OQ-UI-5** | **Дизайн-система/токены: своя или существующая?** Есть ли у FlexCRM Tailwind/токены, к которым прислоняться? Делать ли типизированный TS-theme поверх CSS-переменных? | Определяет дефолт-тему и слой токенов. | CSS-переменные (DTCG 3 слоя); TS-theme — nice-to-have. **Требует проверки стека FlexCRM.** |
| **OQ-UI-6** | **Стор: своё reactive-ядро, zustand, или nanostores?** Внутренняя деталь `@chatom/client`, но влияет на размер и DX адаптеров. | Bundle, переносимость в Vue/vanilla. | Лёгкий собственный emitter/nanostores (framework-agnostic). **Требует решения.** |
| **OQ-UI-7** | **SSR/Inertia-специфика FlexCRM.** Как рендерятся страницы, есть ли lazy-hydration/islands? | Влияет на SSR-стратегию Vue-адаптера. | Client-side mount + гидрация WS в onMounted. **Требует проверки.** |
| **OQ-UI-8** | **Пробелы broadcast в ядре** (edit/delete/reaction/read live — §6.2). Добавляем broadcast в ядро или UI принимает рассинхрон/поллинг? | Определяет «живость» UI и объём доработок ядра. | Добавить broadcast в ядро (атомарно в монорепо); до тех пор — reconcile по reconnect. **Требует решения владельца ядра.** |
| **OQ-UI-9** | **Дашборд/операторский слой (Filament или SPA) — часть UI-SDK или отдельно?** Связано с OQ-OSS-4 ядра (`chatom/dashboard`). | Скоуп SDK; операторский UX отличается от клиентского виджета. | Вне scope UI-SDK; отдельный продукт. |
| **OQ-UI-10** | **Attachments/Search/Mentions/Pins endpoints** — есть ли в текущем ядре или ждать roadmap v0.4-0.5? (§6.2). | Гейтит v0.5 фичи. | Feature-detect; включать по готовности контракта. **Требует проверки кода ядра.** |

---

## Приложение A — соответствие источникам research

- §1, §4 (кастомизация, override, theming) — A1/A2 (stream-chat-react ComponentContext,
  WithComponents, CSS v2 cascade layers), с осознанными улучшениями (split-bundle,
  гранулярные селекторы, явный список override, runtime-тема).
- §2 (монорепо/именование) — A3 (полиглот-монорепо, Changesets, subtree-split,
  trade-off-матрица).
- §3 (слои client/react/vue) — A1 (дерево компонентов, контексты, хуки) + A2
  (трёхслойная headless-first архитектура, adapter pattern, нормализованный стор).
- §5 (встраиваемость) — A4 (Shell-паттерн, доставка iframe/npm/Web Component,
  a11y/i18n/RTL/виртуализация/оптимистичные апдейты/реконнект/SSR/bundle).
- §6 (привязка к API) — A5 (реальная карта endpoint↔resource↔event, сверена с
  `packages/core/routes/api.php`; префикс `api/v1/chatom`).
