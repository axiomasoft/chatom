**FAIL.** Виджетный `plugins` с опубликованным `attachments()` не собирается в рабочий композер: чужая копия Vue и одноразовое чтение списка. Рядом сломанные стили слота, устаревший staged-state и дыры в гейтах. `createAttachmentsClient` (space, `{data}`, signal, `encodeURIComponent`) и карта `exports` ↔ `dist/<module>/<entry>` по статике сходятся.

## Findings

### 1. High — виджет и `attachments()` на разных копиях Vue
`packages/core/js/widget/vite.config.ts:49`, `packages/core/js/vue/keys.ts:11`, `packages/core/modules/attachments/js/vue/useAttachments.ts:66`, `packages/core/js/widget/WidgetRoot.vue:64`

Сборка виджета ничего не помечает external и вшивает свой Vue. `@axiomasoft/chatom/attachments/vue` оставляет `vue` и `@axiomasoft/chatom/vue` внешними. `chatomKey` — это `Symbol("chatom")` на экземпляр модуля.

Сценарий: `import { mount } from "@axiomasoft/chatom/widget"` и `import { attachments } from "@axiomasoft/chatom/attachments/vue"`, затем `mount("#chat", { baseUrl, plugins: [attachments()] })`. Слот `chatom.attachments.input` монтируется рантаймом виджета, а `useAttachments()` вызывает `useChatom()` из пакета Vue. `inject` ищет другой символ, чем `provide` у `ChatProvider` внутри бандла, и setup бросает `No ChatomChat provided`. Композер со слотом не поднимается. `PLAUSIBLE`

### 2. High — `plugins` читаются один раз в setup, `configure()` после upgrade их не применяет
`packages/core/js/widget/WidgetRoot.vue:64`, `packages/core/js/widget/element.ts:84`, `packages/core/js/widget/element.ts:108`, `packages/core/js/widget-demo/main.ts:13`

`import` виджета вызывает `customElements.define`. Уже стоящий в DOM `<chatom-widget>` сразу получает `connectedCallback`, Vue монтирует `WidgetRoot`, цикл по `toRaw(props.config.plugins)` видит `undefined` и `provideExtensions` замораживает пустой реестр. Дальше `el.configure({ plugins })` только пишет реактивный конфиг: `getConfig().plugins` показывает список, а слоты остаются пустыми. `baseUrl` и `echo` в том же вызове доезжают через `connectionKey`. Так устроен и widget-demo: `configure` идёт после import. `mount()` до `appendChild` этот порядок не ломает. `PLAUSIBLE`

### 3. High — CSS вложений вынут из shadow-стилей и из слоя компонентов
`packages/core/js/widget/element.ts:60`, `packages/core/modules/attachments/js/composer.css:1`, `packages/core/modules/attachments/js/files.css:1`, `packages/core/modules/attachments/js/vue/vite.config.ts:17`

`defineCustomElement` кладёт в shadow только `tokens.css` и `chatom.css`. Правила `.chatom-attachments` и `.chatom-message-input__attach` из `chatom.css` убраны. Сборка `attachments/vue` — обычный lib mode без `customElement: true`, стили уходят в `style.css`, на компоненте их нет.

Сценарий A: виджет с плагином, сообщение с `attachments[]`. Чипы и кнопка 📎 рисуются внутри shadow. Импорт `style.css` на странице туда не попадает. Классы остаются без правил из бывшего `chatom.css`.

Сценарий B: приложение с `createChatom` и `@layer chatom.overrides { .chatom-attachment--file { … } }`. Новые правила лежат вне слоя, слой `chatom.overrides` их не перекрывает. Раньше те же селекторы были в `@layer chatom.components`. `PLAUSIBLE`

### 4. Medium — `disableAttachments` прячет превью и всё равно отправляет файлы
`packages/core/js/vue/components/MessageInput.vue:42`, `packages/core/js/vue/components/MessageInput.vue:91`

`RowComponent` при `disableAttachments` становится `PlainRow`. Слот размонтируется, `setFilesRow` обнуляет `filesRow`, а `staged` родителя не чистится.

Сценарий: модуль зарегистрирован, файл уже загружен, родитель ставит `disableAttachments`. Превью исчезает, textarea пустая, Send остаётся активным (`staged.length > 0`). Submit кладёт скрытый attachment в тело и не вызывает `clear()`, `blob:` URL остаётся. `PLAUSIBLE`

### 5. Medium — смена `channelId` не сбрасывает staged, размонтирование не отзывает object URL
`packages/core/modules/attachments/js/vue/MessageInputAttachments.vue:24`, `packages/core/modules/attachments/js/vue/useAttachments.ts:72`, `packages/core/js/vue/components/ChannelView.vue:134`

`useAttachments` читает `channelId` только в момент `upload` и не следит за ним. `onScopeDispose` / `onUnmounted` нет. `ChannelView` вешает `MessageInput` без `:key`.

Сценарий: `<ChannelView :channel-id="a" />`, файл уходит на канал `a`, затем `channel-id` становится `b` без ремаунта. Тот же staged уходит в `send` канала `b`. В виджете `ChatWindow` ключует `ChannelView`, экземпляр умирает, но `URL.createObjectURL` никто не ревокает, а уже начатый `upload` не абортится. `PLAUSIBLE`

### 6. Medium — `checkBundleGraph` не видит фреймворк, который Rollup заинлайнил
`scripts/js-quality.mjs:204`, `packages/core/js/core/vite.config.ts:11`, `packages/core/modules/attachments/js/headless/vite.config.ts:10`

Гейт смотрит только спеки `from` / `import()` в `.js`. У core external — только `laravel-echo`. У headless — только `@axiomasoft/chatom`. `vue` и `react` в эти бандлы вшиваются.

Сценарий: в `attachments/js/headless` появляется `import … from "vue"`. Vite кладёт Vue внутрь `dist/attachments/headless/index.js` без спеки `vue`. `checkBundleGraph` возвращает ok, а `./attachments` содержит фреймворк. Текущие исходники headless Vue не импортируют; обход в гейте есть. `widget` и `generated` обход не сканирует. `PLAUSIBLE`

### 7. Medium — типы модулей резолвятся в `dist`, а `typecheck` его не пишет
`packages/core/package.json:120`, `tsconfig.eslint.json:8`, `packages/testkit/js/__tests__/contracts.test.ts:5`

`@axiomasoft/chatom` и `@axiomasoft/chatom/vue` из `modules/*/js` идут в `exports` → `dist/*.d.ts`. `build:types` сначала эмитит core, потом модули. `typecheck` делает `vue-tsc --noEmit` и сразу `build-module-js typecheck`. `quality:js` перед этим вызывает `pnpm build`. Голый `pnpm typecheck` на чистом дереве не находит декларации. Повторный прогон со старым `dist` проверяет модули против прежних `.d.ts`, пока core `--noEmit` уже видит новый исходник.

`tsconfig.eslint.json` добавляет только `@axiomasoft/chatom/attachments` и `@axiomasoft/chatom/poll/vue`. Импорты testkit на `attachments/vue`, `attachments/react`, `voice-message/*`, `poll/react`, `forum/vue` уходят в `dist`, не в исходники модулей. `PLAUSIBLE`

### 8. Low — развилки путей завязаны на `/`
`scripts/build-module-js.mjs:28`, `scripts/js-quality.mjs:60`

`compiler()` выбирает `tsc`, если путь содержит `"/react/"`. `path.join` на Windows даёт `modules\poll\js\react\tsconfig.build.json`, условие ложно, декларации React собирает `vue-tsc`.

Фильтр гигиены комментариев — `\/(?:generated|__tests__|node_modules)\/`. На Windows `__tests__` и `generated` этим регексом не отсекаются, и гейт читает тестовые файлы. `PLAUSIBLE`